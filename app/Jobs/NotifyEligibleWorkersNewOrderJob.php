<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\GenderPreference;
use App\Enums\SystemAlertStatus;
use App\Models\SystemAlert;
use App\Models\Worker;
use App\Notifications\Cleaning\NewOrderRequestNotification;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Services\CleaningGeographicDispatchService;
use Modules\Cleaning\Enums\CleaningAssignmentMode;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Events\CleaningBookingCreated;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Services\DepositService;
use Modules\Cleaning\Services\WorkerBookingScheduleConflictService;
use Modules\Cleaning\Services\WorkerOrderSolvencyService;
use Throwable;

final class NotifyEligibleWorkersNewOrderJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly int $cleaningBookingId
    ) {
        // This job is dispatched from model observers that may run inside
        // active DB transactions. Delay queue push until commit so the booking
        // is visible to the worker process.
        $this->afterCommit();
    }

    public function handle(): void
    {
        $booking = CleaningBooking::find($this->cleaningBookingId);
        if (! $booking) {
            return;
        }

        $status = $booking->status instanceof \BackedEnum
            ? $booking->status->value
            : (string) $booking->status;
        if ($booking->contract_version === 'v3') {
            if (! in_array($status, ['completed', 'cancelled'], true)
                && app(CleaningGeographicDispatchService::class)->hasOpenWorkerSlots($booking)) {
                $this->dispatchV3Visits($booking);
            }
            return;
        }
        if (! in_array($status, ['pending', 'worker_assigned'], true) || ! app(CleaningGeographicDispatchService::class)->hasOpenWorkerSlots($booking)) {
            return;
        }

        $depositService = app(DepositService::class);
        $solvencyService = app(WorkerOrderSolvencyService::class);
        $scheduleConflictService = app(WorkerBookingScheduleConflictService::class);
        $bookingDateTime = $this->bookingDateTime($booking);

        $assignmentMode = $booking->resolvedAssignmentMode();
        $searchStartedAt = $booking->search_started_at ?? $booking->created_at;
        $rejectedWorkerIds = $booking->rejections()
            ->where('rejected_at', '>=', $searchStartedAt)
            ->pluck('worker_id')->map(static fn (mixed $workerId): int => (int) $workerId)->all();
        $acceptedWorkerIds = $booking->workerAssignments()
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->pluck('worker_id')
            ->map(static fn (mixed $workerId): int => (int) $workerId)
            ->all();

        if ((string) ($booking->worker_scope ?? '') === CleaningBooking::WORKER_SCOPE_SPECIFIC) {
            $this->dispatchToSpecificWorkers(
                $booking,
                $bookingDateTime,
                $rejectedWorkerIds,
                $acceptedWorkerIds,
                $depositService,
                $solvencyService,
                $scheduleConflictService,
            );

            return;
        }

        if ($assignmentMode === CleaningAssignmentMode::PreferredWorker->value && $booking->preferred_worker_id !== null) {
            if (in_array((int) $booking->preferred_worker_id, $acceptedWorkerIds, true)) {
                return;
            }

            $worker = Worker::query()
                ->whereKey($booking->preferred_worker_id)
                ->where('is_active', true)
                ->where(function ($query): void {
                    $query->whereNull('is_suspended')->orWhere('is_suspended', false);
                })
                ->whereHas('user', function ($query): void {
                    $query->where('is_active', true);
                })
                ->whereNotIn('id', $rejectedWorkerIds)
                ->with(['user', 'deposit'])
                ->first();

            if (! $worker instanceof Worker || ! $this->isDispatchable($worker, $booking, $bookingDateTime, $depositService, $scheduleConflictService)) {
                $this->createDispatchAlert(
                    $booking,
                    'preferred_worker_not_eligible',
                    'Preferred worker is not currently eligible or available for this booking.',
                    ['preferredWorkerId' => (int) $booking->preferred_worker_id],
                );

                return;
            }

            $solvency = $solvencyService->solvencyPayloadForBooking($worker, $booking);
            if ((bool) $solvency['canReceiveOrder']) {
                $this->notifyWorkerAboutNewOrder($worker, $booking);

                return;
            }

            $this->createDispatchAlert(
                $booking,
                'preferred_worker_insufficient_commission_capacity',
                'Preferred worker cannot cover the platform commission for this booking.',
                ['preferredWorkerId' => (int) $booking->preferred_worker_id, 'solvency' => $solvency],
            );

            return;
        }

        $workers = Worker::query()
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('is_suspended')->orWhere('is_suspended', false);
            })
            ->whereHas('user', function ($query): void {
                $query->where('is_active', true);
            })
            ->when(
                $booking->gender_preference instanceof GenderPreference
                    && $booking->gender_preference !== GenderPreference::Any,
                fn ($query) => $query->where('gender', $booking->gender_preference->value),
            )
            ->whereNotIn('id', array_values(array_unique(array_merge($rejectedWorkerIds, $acceptedWorkerIds))))
            ->with(['user', 'deposit'])
            ->get()
            ->filter(fn (Worker $worker): bool => app(CleaningGeographicDispatchService::class)->isWithinRadius($worker, $booking));

        if ($workers->isEmpty()) {
            $this->createDispatchAlert(
                $booking,
                'no_workers_within_radius',
                'No eligible worker is currently within the booking dispatch radius.',
            );

            return;
        }

        $notifiedCount = 0;
        $ineligibleCount = 0;
        $financiallyBlockedCount = 0;
        $lastBlockedPayload = null;

        foreach ($workers as $worker) {
            if (! $this->isDispatchable($worker, $booking, $bookingDateTime, $depositService, $scheduleConflictService)) {
                $ineligibleCount++;

                continue;
            }

            $solvency = $solvencyService->solvencyPayloadForBooking($worker, $booking);
            if (! (bool) $solvency['canReceiveOrder']) {
                $financiallyBlockedCount++;
                $lastBlockedPayload = $solvency;

                continue;
            }

            $this->notifyWorkerAboutNewOrder($worker, $booking);
            $notifiedCount++;
        }

        if ($notifiedCount === 0 && $financiallyBlockedCount > 0) {
            $this->createDispatchAlert(
                $booking,
                'no_financially_solvent_workers',
                'No eligible worker has enough deposit or remaining debt capacity to cover the booking platform commission.',
                [
                    'financiallyBlockedWorkersCount' => $financiallyBlockedCount,
                    'lastBlockedSolvencyPayload' => $lastBlockedPayload,
                ],
            );
        }

        if ($notifiedCount === 0 && $financiallyBlockedCount === 0 && $ineligibleCount > 0) {
            $this->createDispatchAlert(
                $booking,
                'no_dispatch_eligible_workers',
                'Workers match the booking radius, but none are currently available and eligible for dispatch.',
                ['ineligibleWorkersCount' => $ineligibleCount],
            );
        }
    }

    /**
     * @param  array<int, int>  $rejectedWorkerIds
     * @param  array<int, int>  $acceptedWorkerIds
     */
    private function dispatchToSpecificWorkers(
        CleaningBooking $booking,
        ?Carbon $bookingDateTime,
        array $rejectedWorkerIds,
        array $acceptedWorkerIds,
        DepositService $depositService,
        WorkerOrderSolvencyService $solvencyService,
        WorkerBookingScheduleConflictService $scheduleConflictService,
    ): void {
        $specificWorkerIds = array_values(array_diff(
            $booking->specificWorkerIds(),
            $rejectedWorkerIds,
            $acceptedWorkerIds,
        ));

        if ($specificWorkerIds === []) {
            $this->createDispatchAlert(
                $booking,
                'specific_workers_exhausted',
                'No customer-selected worker remains eligible for this recurring booking.',
                ['specificWorkerIds' => $booking->specificWorkerIds()],
            );

            return;
        }

        $workers = Worker::query()
            ->whereIn('id', $specificWorkerIds)
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('is_suspended')->orWhere('is_suspended', false);
            })
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->when(
                $booking->gender_preference instanceof GenderPreference
                    && $booking->gender_preference !== GenderPreference::Any,
                fn ($query) => $query->where('gender', $booking->gender_preference->value),
            )
            ->with(['user', 'deposit'])
            ->get();

        $notifiedCount = 0;
        $blockedWorkerIds = [];

        foreach ($workers as $worker) {
            if (! $this->isDispatchable($worker, $booking, $bookingDateTime, $depositService, $scheduleConflictService)) {
                $blockedWorkerIds[] = (int) $worker->id;

                continue;
            }

            $solvency = $solvencyService->solvencyPayloadForBooking($worker, $booking);
            if (! (bool) $solvency['canReceiveOrder']) {
                $blockedWorkerIds[] = (int) $worker->id;

                continue;
            }

            $this->notifyWorkerAboutNewOrder($worker, $booking);
            $notifiedCount++;
        }

        if ($notifiedCount === 0) {
            $this->createDispatchAlert(
                $booking,
                'specific_workers_unavailable',
                'None of the customer-selected workers is currently available and eligible for this recurring booking.',
                [
                    'specificWorkerIds' => $booking->specificWorkerIds(),
                    'blockedWorkerIds' => array_values(array_unique($blockedWorkerIds)),
                ],
            );
        }
    }

    private function isDispatchable(
        Worker $worker,
        CleaningBooking $booking,
        ?Carbon $bookingDateTime,
        DepositService $depositService,
        WorkerBookingScheduleConflictService $scheduleConflictService,
    ): bool {
        // Only the customer's destination coordinates are required.
        // Configured worker hours and the retired mission-start location do
        // not determine whether an order can reach the worker.
        if (! app(CleaningGeographicDispatchService::class)->hasRequiredLocations($worker, $booking)) {
            return false;
        }

        if ($booking->excludesWorker((int) $worker->id) || ! $worker->acceptsBookingType($booking)) {
            return false;
        }

        if (
            $worker->user === null
            || ! (bool) $worker->user->is_active
            || ! $depositService->isWorkerEligibleForDispatch($worker)
        ) {
            return false;
        }

        // Preserve protection against collisions with already accepted work.
        return ! $scheduleConflictService->hasConflict($worker, $booking);
    }

    private function bookingDateTime(CleaningBooking $booking): ?Carbon
    {
        if ($booking->scheduled_date === null || $booking->scheduled_time === null) {
            return null;
        }

        try {
            return Carbon::parse(
                $booking->scheduled_date->format('Y-m-d').' '.mb_trim((string) $booking->scheduled_time),
                config('app.timezone'),
            );
        } catch (Throwable) {
            return null;
        }
    }

    private function dispatchV3Visits(CleaningBooking $booking): void
    {
        $visibility = app(\Modules\Cleaning\Services\CleaningBookingWorkerSessionVisibilityService::class);
        $acceptance = app(\Modules\Cleaning\Services\CleaningBookingSessionAcceptanceService::class);
        Worker::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('is_suspended')->orWhere('is_suspended', false))
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->with(['user', 'deposit'])->chunkById(100, function ($workers) use ($booking, $visibility, $acceptance): void {
                foreach ($workers as $worker) {
                    $open = $visibility->visibleSessions($booking, $worker)->contains(
                        fn (CleaningBookingSession $visit): bool => $visit->remainingWorkerCount() > 0
                            && ! $visit->workerAssignments->contains(fn ($assignment) => (int) $assignment->worker_id === (int) $worker->id)
                            && $acceptance->canAcceptSession($booking, $visit, $worker)
                    );
                    if ($open) {
                        $this->notifyWorkerAboutNewOrder($worker, $booking);
                    }
                }
            });
    }

    private function notifyWorkerAboutNewOrder(Worker $worker, CleaningBooking $booking): void
    {
        if (! $worker->user) {
            return;
        }

        // Expansion retries target only workers who have not received this booking.
        $alreadyNotified = DB::table('notifications')
            ->where('created_at', '>=', $booking->search_started_at ?? $booking->created_at)
            ->where('type', NewOrderRequestNotification::class)
            ->where('notifiable_id', $worker->user->id)
            ->where('notifiable_type', $worker->user->getMorphClass())
            ->where(function ($query) use ($booking): void {
                $query->where('data->bookingId', $booking->id)
                    ->orWhere('data->orderId', $booking->id);
            })
            ->exists();
        if ($alreadyNotified) {
            return;
        }

        try {
            $worker->user->notify(new NewOrderRequestNotification($booking));
        } catch (Throwable $exception) {
            Log::warning('Cleaning new order notification failed.', [
                'booking_id' => $booking->id,
                'worker_id' => $worker->id,
                'user_id' => $worker->user->id,
                'message' => $exception->getMessage(),
            ]);
        }

        // V3 sends a private invalidation signal only. Never broadcast
        // the parent-level price, address, roster or whole-booking payload.
        if ($booking->contract_version === 'v3') {
            try {
                event(new \Modules\Cleaning\Events\CleaningV3WorkerOffersChanged((int) $worker->id));
            } catch (Throwable $exception) {
                Log::warning('Cleaning V3 worker feed refresh failed.', [
                    'booking_id' => $booking->id,
                    'worker_id' => $worker->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        } else {
            $this->broadcastNewOrderToWorker($worker, $booking);
        }
    }

    private function broadcastNewOrderToWorker(Worker $worker, CleaningBooking $booking): void
    {
        try {
            event(new CleaningBookingCreated(
                cleaningBookingId: (int) $booking->id,
                workerId: (int) $worker->id,
                booking: $this->bookingBroadcastPayload($booking),
            ));
        } catch (Throwable $exception) {
            Log::warning('Cleaning new order realtime broadcast failed.', [
                'booking_id' => $booking->id,
                'worker_id' => $worker->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingBroadcastPayload(CleaningBooking $booking): array
    {
        return [
            'id' => (int) $booking->id,
            'bookingId' => (int) $booking->id,
            'cleaningBookingId' => (int) $booking->id,
            'bookingNumber' => (string) $booking->booking_number,
            'booking_number' => (string) $booking->booking_number,
            'status' => $booking->status?->value ?? (string) $booking->status,
            'order_status' => $booking->status?->value ?? (string) $booking->status,
            'scheduledDate' => $booking->scheduled_date?->format('Y-m-d'),
            'scheduled_date' => $booking->scheduled_date?->format('Y-m-d'),
            'scheduledTime' => (string) $booking->scheduled_time,
            'scheduled_time' => (string) $booking->scheduled_time,
            'propertyType' => (string) $booking->property_type,
            'property_type' => (string) $booking->property_type,
            'type' => (string) ($booking->booking_kind ?? 'standard') === 'open_time'
                ? 'hourly_worker'
                : ((string) $booking->property_type === 'event_assistance' ? 'events' : 'cleaning'),
            'bookingKind' => (string) ($booking->booking_kind ?? 'standard'),
            'booking_kind' => (string) ($booking->booking_kind ?? 'standard'),
            'neighborhoodId' => $booking->neighborhood_id,
            'neighborhood_id' => $booking->neighborhood_id,
            'neighborhoodName' => $booking->neighborhood_name,
            'neighborhood_name' => $booking->neighborhood_name,
            'totalPrice' => (float) ($booking->total_price ?? 0),
            'total_price' => (float) ($booking->total_price ?? 0),
            'numberOfWorkers' => (int) ($booking->number_of_workers ?? 1),
            'number_of_workers' => (int) ($booking->number_of_workers ?? 1),
            'workerScope' => $booking->resolvedWorkerScope(),
            'specificWorkerIds' => $booking->resolvedWorkerScope() === CleaningBooking::WORKER_SCOPE_SPECIFIC
                ? $booking->specificWorkerIds()
                : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createDispatchAlert(CleaningBooking $booking, string $reasonCode, string $message, array $payload = []): void
    {
        SystemAlert::query()->updateOrCreate(
            [
                'booking_id' => $booking->id,
                'booking_type' => $booking->getMorphClass(),
                'alert_type' => AlertType::AnomalyDetected->value,
            ],
            [
                'severity' => AlertSeverity::High->value,
                'status' => SystemAlertStatus::New->value,
                'payload' => array_merge([
                    'source' => 'cleaning_order_dispatch',
                    'reasonCode' => $reasonCode,
                    'message' => $message,
                    'bookingId' => $booking->id,
                    'neighborhoodId' => $booking->neighborhood_id,
                    'neighborhoodName' => $booking->neighborhood_name,
                ], $payload),
            ],
        );
    }
}
