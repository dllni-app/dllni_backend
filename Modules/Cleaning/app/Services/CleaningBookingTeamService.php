<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use App\Support\Broadcast\BroadcastAfterResponse;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Cleaning\Enums\CleaningAssignmentMode;
use Modules\Cleaning\Enums\CleaningBookingRoomAssignmentSource;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Events\CleaningBookingTeamUpdated;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingRoom;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Support\WorkerRoomAssignmentPlanner;

final class CleaningBookingTeamService
{
    public function __construct(
        private readonly CleaningPricingCalculator $pricingCalculator,
        private readonly DepositService $depositService,
        private readonly WorkerTrustService $workerTrustService,
        private readonly WorkerOrderSolvencyService $solvencyService,
    ) {}

    public function normalizeAssignmentMode(?string $assignmentMode, ?int $preferredWorkerId, ?int $numberOfWorkers = null): string
    {
        $normalized = $assignmentMode !== null ? mb_strtolower(mb_trim($assignmentMode)) : null;

        if ($normalized === CleaningAssignmentMode::PreferredWorker->value) {
            return CleaningAssignmentMode::PreferredWorker->value;
        }

        if ($normalized === CleaningAssignmentMode::OpenCount->value) {
            return CleaningAssignmentMode::OpenCount->value;
        }

        if ($preferredWorkerId !== null && ($numberOfWorkers === null || $numberOfWorkers <= 1)) {
            return CleaningAssignmentMode::PreferredWorker->value;
        }

        return CleaningAssignmentMode::OpenCount->value;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $workerRoomAssignments
     */
    public function syncRooms(CleaningBooking $booking, ?array $workerRoomAssignments = null): void
    {
        DB::transaction(function () use ($booking, $workerRoomAssignments): void {
            $booking = CleaningBooking::query()
                ->whereKey($booking->id)
                ->lockForUpdate()
                ->firstOrFail();

            $hasAcceptedAssignments = CleaningBookingWorkerAssignment::query()
                ->where('cleaning_booking_id', $booking->id)
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
                ->exists();

            if ($hasAcceptedAssignments) {
                throw ValidationException::withMessages([
                    'order' => ['Room or pricing fields cannot be rebuilt after a worker has accepted the booking.'],
                ]);
            }

            CleaningBookingRoom::query()
                ->where('cleaning_booking_id', $booking->id)
                ->delete();

            $plan = WorkerRoomAssignmentPlanner::plan(
                is_array($booking->property_details) ? $booking->property_details : [],
                $workerRoomAssignments,
                $this->resolveAssignmentMode($booking),
                max(1, (int) ($booking->number_of_workers ?? 1)),
                $booking->preferred_worker_id !== null ? (int) $booking->preferred_worker_id : null,
            );
            $rooms = $plan['derivedRooms'];
            $roomPlans = $plan['roomPlans'];

            foreach ($rooms as $room) {
                $plannedAssignment = $roomPlans[$room['room_key']] ?? null;

                CleaningBookingRoom::query()->create([
                    'cleaning_booking_id' => $booking->id,
                    'room_key' => $room['room_key'],
                    'room_type' => $room['room_type'],
                    'room_size' => $room['room_size'],
                    'display_label' => $room['display_label'],
                    'weight' => $room['weight'],
                    'planned_worker_slot' => $plannedAssignment['workerSlot'] ?? null,
                    'planned_preferred_worker_id' => $plannedAssignment['preferredWorkerId'] ?? null,
                    'assigned_worker_id' => null,
                    'assignment_source' => null,
                ]);
            }
        });

        $this->broadcastTeamUpdated($booking->fresh(['rooms', 'workerAssignments.worker.user']));
    }

    public function acceptWorker(
        CleaningBooking $booking,
        Worker $worker,
        ?array $roomIds = null,
        bool $preserveExistingRooms = false,
        bool $adminOverride = false,
    ): CleaningBooking {
        return DB::transaction(function () use ($booking, $worker, $roomIds, $preserveExistingRooms, $adminOverride): CleaningBooking {
            $booking = $this->lockBooking($booking->id);
            $worker = Worker::query()
                ->whereKey($worker->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureAcceptableBooking($booking, $worker, $adminOverride);
            if (! $adminOverride) {
                $this->solvencyService->assertWorkerCanAcceptBooking($worker, $booking, $roomIds);
            }

            if (! $adminOverride && ! $this->depositService->isWorkerEligibleForDispatch($worker)) {
                throw new InvalidArgumentException('Worker is not eligible to accept new requests.');
            }

            $assignment = CleaningBookingWorkerAssignment::query()
                ->where('cleaning_booking_id', $booking->id)
                ->where('worker_id', $worker->id)
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                $assignment = CleaningBookingWorkerAssignment::query()->create([
                    'cleaning_booking_id' => $booking->id,
                    'worker_id' => $worker->id,
                    'status' => CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value,
                    'accepted_at' => now(),
                    'start_approved_at' => null,
                    'room_count' => 0,
                    'rooms_weight' => 0,
                    'service_share_amount' => 0,
                    'travel_fee' => 0,
                    'admin_margin_amount' => 0,
                    'worker_amount' => 0,
                    'currency' => (string) config('app.currency', 'SYP'),
                ]);
            } else {
                if (in_array($assignment->status, CleaningBookingWorkerAssignmentStatus::acceptedStatuses(), true)) {
                    throw new InvalidArgumentException('Worker has already accepted this booking.');
                }

                $assignment->forceFill([
                    'status' => CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart,
                    'accepted_at' => $assignment->accepted_at ?? now(),
                    'start_approved_at' => null,
                ])->save();
            }

            if ($roomIds !== null) {
                $this->claimRoomsForWorker(
                    $booking, $worker->id, $roomIds,
                    $preserveExistingRooms ? CleaningBookingRoomAssignmentSource::Admin : CleaningBookingRoomAssignmentSource::Worker,
                );
            }

            $booking = $this->recalculateBookingTeam(
                $booking, finalizeBooking: $this->isTeamFulfilled($booking), preserveExistingRooms: $preserveExistingRooms,
            );

            return $booking->fresh([
                'customer',
                'worker.user',
                'preferredWorker.user',
                'rooms.assignedWorker.user',
                'workerAssignments.worker.user',
                'addons',
                'billingPolicy',
                'timeWarnings',
                'disputes',
            ]);
        });
    }

    public function claimRooms(CleaningBooking $booking, Worker $worker, ?array $roomIds = null): CleaningBooking
    {
        return DB::transaction(function () use ($booking, $worker, $roomIds): CleaningBooking {
            $booking = $this->lockBooking($booking->id);

            $assignment = $this->acceptedAssignmentForWorker($booking->id, $worker->id);

            if ($assignment === null) {
                throw new InvalidArgumentException('Worker must accept the booking before claiming rooms.');
            }

            if ($booking->status !== CleaningBookingStatus::Pending) {
                throw new InvalidArgumentException('Rooms can only be claimed while the booking is still searching.');
            }

            $this->claimRoomsForWorker(
                $booking,
                $worker->id,
                $roomIds,
                CleaningBookingRoomAssignmentSource::Worker,
            );

            $booking = $this->recalculateBookingTeam($booking, finalizeBooking: $this->isTeamFulfilled($booking));

            return $booking->fresh([
                'customer',
                'worker.user',
                'preferredWorker.user',
                'rooms.assignedWorker.user',
                'workerAssignments.worker.user',
                'addons',
                'billingPolicy',
                'timeWarnings',
                'disputes',
            ]);
        });
    }

    public function rejectWorker(
        CleaningBooking $booking,
        Worker $worker,
        ?string $reason = null,
        bool $applyWorkerPenalty = true,
        bool $recalculateTeam = true,
    ): CleaningBooking {
        return DB::transaction(function () use ($booking, $worker, $reason, $applyWorkerPenalty, $recalculateTeam): CleaningBooking {
            $booking = $this->lockBooking($booking->id);

            if (! $booking->allowsSpecificWorker((int) $worker->id)) {
                throw new InvalidArgumentException('Booking is reserved for selected workers.');
            }

            if (! in_array($booking->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)) {
                throw new InvalidArgumentException('Booking cannot be rejected in current status.');
            }

            $assignment = CleaningBookingWorkerAssignment::query()
                ->where('cleaning_booking_id', $booking->id)
                ->where('worker_id', $worker->id)
                ->lockForUpdate()
                ->first();

            $hadAccepted = $assignment !== null
                && in_array($assignment->status, CleaningBookingWorkerAssignmentStatus::acceptedStatuses(), true);

            if ($assignment !== null) {
                $assignment->forceFill([
                    'status' => filled($reason)
                        ? CleaningBookingWorkerAssignmentStatus::Rejected
                        : CleaningBookingWorkerAssignmentStatus::Withdrawn,
                    'room_count' => 0,
                    'rooms_weight' => 0,
                    'service_share_amount' => 0,
                    'travel_fee' => 0,
                    'admin_margin_amount' => 0,
                    'worker_amount' => 0,
                    'start_approved_at' => null,
                ])->save();
            }

            $booking->rejections()->updateOrCreate(
                ['worker_id' => $worker->id],
                [
                    'reason' => $reason,
                    'rejected_at' => now(),
                ]
            );

            CleaningBookingRoom::query()
                ->where('cleaning_booking_id', $booking->id)
                ->where('assigned_worker_id', $worker->id)
                ->update([
                    'assigned_worker_id' => null,
                    'assignment_source' => null,
                ]);

            if ($recalculateTeam) {
                $booking = $this->recalculateBookingTeam($booking, finalizeBooking: false);
            }

            if ($hadAccepted && $applyWorkerPenalty) {
                $this->workerTrustService->applyRejectAfterAcceptPenalty($worker, $booking);
            }

            return $booking->fresh([
                'customer',
                'worker.user',
                'preferredWorker.user',
                'rooms.assignedWorker.user',
                'workerAssignments.worker.user',
                'addons',
                'billingPolicy',
                'timeWarnings',
                'disputes',
            ]);
        });
    }

    /**
     * Assign an additional eligible worker to an available slot without removing
     * any of the selected workers or changing the requested team size.
     */
    public function addWorkerByAdmin(CleaningBooking $booking, Worker $worker, ?array $roomIds = null): CleaningBooking
    {
        return DB::transaction(function () use ($booking, $worker, $roomIds): CleaningBooking {
            $booking = $this->lockBooking($booking->id);

            if (! in_array($booking->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)) {
                throw new InvalidArgumentException('Booking cannot be accepted in current status.');
            }
            if ($this->acceptedAssignmentForWorker($booking->id, $worker->id) !== null) {
                throw new InvalidArgumentException('Worker has already accepted this booking.');
            }
            if ($this->isTeamFulfilled($booking)) {
                throw new InvalidArgumentException('Booking already has the required number of workers.');
            }

            $selectedIds = $booking->specificWorkerIds();
            if ($selectedIds !== [] && ! $booking->allowsSpecificWorker((int) $worker->id)) {
                // Only the admin action can extend this private allowlist.
                // Any failure in acceptance rolls back the new authorization.
                $booking->forceFill([
                    'specific_worker_ids' => [...$selectedIds, (int) $worker->id],
                ])->save();
            }

            return $this->acceptWorker(
                $booking->fresh(), $worker, $roomIds, preserveExistingRooms: $selectedIds !== [], adminOverride: true,
            );
        });
    }

    /**
     * Replace an accepted worker in one transaction. Administrative changes must
     * not trigger the worker's voluntary-withdrawal trust penalty.
     */
    public function replaceWorkerByAdmin(
        CleaningBooking $booking,
        Worker $outgoing,
        Worker $incoming,
        ?string $reason = null,
    ): CleaningBooking {
        return DB::transaction(function () use ($booking, $outgoing, $incoming, $reason): CleaningBooking {
            $booking = $this->lockBooking($booking->id);
            if ((int) $outgoing->id === (int) $incoming->id) {
                throw new InvalidArgumentException('يجب اختيار عامل بديل مختلف عن العامل الحالي.');
            }
            if (! in_array($booking->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)) {
                throw new InvalidArgumentException('Booking cannot be accepted in current status.');
            }

            $selectedIds = $booking->specificWorkerIds();
            $outgoingAccepted = $this->acceptedAssignmentForWorker($booking->id, $outgoing->id) !== null;
            $outgoingSelected = in_array((int) $outgoing->id, $selectedIds, true)
                || (int) ($booking->preferred_worker_id ?? 0) === (int) $outgoing->id;

            if (! $outgoingAccepted && ! $outgoingSelected) {
                throw new InvalidArgumentException('The outgoing worker is not selected or assigned to this booking.');
            }
            if ($this->acceptedAssignmentForWorker($booking->id, $incoming->id) !== null
                || in_array((int) $incoming->id, $selectedIds, true)) {
                throw new InvalidArgumentException('The replacement worker is already selected or assigned to this booking.');
            }

            // Capture the outgoing worker's rooms before releasing the assignment.
            // Do not rebalance other workers during the intermediate removal.
            $roomIds = $booking->rooms()
                ->where(function ($query) use ($outgoing): void {
                    $query->where('assigned_worker_id', $outgoing->id)
                        ->orWhere(function ($planned) use ($outgoing): void {
                            $planned->whereNull('assigned_worker_id')
                                ->where('planned_preferred_worker_id', $outgoing->id);
                        });
                })
                ->lockForUpdate()->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            if ($outgoingAccepted) {
                $booking = $this->rejectWorker($booking, $outgoing, $reason, false, false);
            }

            $newWorkerIds = array_values(array_unique(array_map(
                static fn (int $workerId): int => $workerId === (int) $outgoing->id
                    ? (int) $incoming->id
                    : $workerId,
                $selectedIds,
            )));
            $booking->forceFill([
                'specific_worker_ids' => $newWorkerIds === [] ? null : $newWorkerIds,
                'preferred_worker_id' => (int) ($booking->preferred_worker_id ?? 0) === (int) $outgoing->id
                    ? (int) $incoming->id
                    : $booking->preferred_worker_id,
            ])->save();

            $booking->rooms()->where('planned_preferred_worker_id', $outgoing->id)
                ->update(['planned_preferred_worker_id' => $incoming->id]);

            // Retain the regular acceptance guards, including expiry and eligibility.
            // A failed acceptance rolls back every change in the outer transaction.
            return $this->acceptWorker(
                $booking->fresh(), $incoming, $roomIds === [] ? null : $roomIds, preserveExistingRooms: true, adminOverride: true,
            );
        });
    }

    /**
     * @param  array<int, array{roomId:int, workerId:?int}>  $assignments
     */
    public function assignRoomsFromCustomer(CleaningBooking $booking, array $assignments): CleaningBooking
    {
        return DB::transaction(function () use ($booking, $assignments): CleaningBooking {
            $booking = $this->lockBooking($booking->id);

            if (in_array($booking->status, [CleaningBookingStatus::InProgress, CleaningBookingStatus::Completed, CleaningBookingStatus::Cancelled], true)) {
                throw new InvalidArgumentException('Rooms cannot be reassigned in the current status.');
            }

            $acceptedWorkerIds = $this->acceptedAssignmentWorkerIds($booking->id);
            $roomsById = CleaningBookingRoom::query()
                ->where('cleaning_booking_id', $booking->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($assignments as $assignment) {
                $roomId = (int) $assignment['roomId'];
                $workerId = isset($assignment['workerId']) && $assignment['workerId'] !== null ? (int) $assignment['workerId'] : null;

                $room = $roomsById->get($roomId);
                if (! $room instanceof CleaningBookingRoom) {
                    throw new InvalidArgumentException('One or more room assignments are invalid.');
                }

                if ($workerId !== null && ! in_array($workerId, $acceptedWorkerIds, true)) {
                    throw new InvalidArgumentException('Rooms can only be assigned to accepted workers.');
                }

                $room->forceFill([
                    'assigned_worker_id' => $workerId,
                    'assignment_source' => $workerId !== null
                        ? CleaningBookingRoomAssignmentSource::Customer
                        : null,
                ])->save();
            }

            $shouldFinalize = $this->isTeamFulfilled($booking) || $booking->status === CleaningBookingStatus::WorkerAssigned;

            $booking = $this->recalculateBookingTeam($booking, finalizeBooking: $shouldFinalize);

            return $booking->fresh([
                'customer',
                'worker.user',
                'preferredWorker.user',
                'rooms.assignedWorker.user',
                'workerAssignments.worker.user',
                'addons',
                'billingPolicy',
                'timeWarnings',
                'disputes',
            ]);
        });
    }

    public function recalculateBookingTeam(CleaningBooking $booking, bool $finalizeBooking = false, bool $preserveExistingRooms = false): CleaningBooking
    {
        $booking = $this->lockBooking($booking->id);
        $this->repairMissingRoomPlan($booking);

        $roomQuery = CleaningBookingRoom::query()
            ->where('cleaning_booking_id', $booking->id)
            ->lockForUpdate();

        $assignmentQuery = CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $booking->id)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->lockForUpdate();

        $rooms = $roomQuery->get()->values();
        $acceptedAssignments = $assignmentQuery->get()->values();
        $totalRoomWeight = round((float) $rooms->sum(fn (CleaningBookingRoom $room): float => (float) $room->weight), 2);

        if ($acceptedAssignments->isNotEmpty()) {
            $this->applyPlannedAssignmentsToAcceptedWorkers($booking, $rooms, $acceptedAssignments, $preserveExistingRooms);
            $rooms = CleaningBookingRoom::query()
                ->where('cleaning_booking_id', $booking->id)
                ->lockForUpdate()
                ->get()
                ->values();
            $totalRoomWeight = round((float) $rooms->sum(fn (CleaningBookingRoom $room): float => (float) $room->weight), 2);
        }

        if ($finalizeBooking && $acceptedAssignments->isNotEmpty()) {
            $this->autoBalanceUnassignedRooms($rooms, $acceptedAssignments);
            $rooms = CleaningBookingRoom::query()
                ->where('cleaning_booking_id', $booking->id)
                ->lockForUpdate()
                ->get()
                ->values();
            $totalRoomWeight = round((float) $rooms->sum(fn (CleaningBookingRoom $room): float => (float) $room->weight), 2);
        }

        $subtotal = round(((float) ($booking->base_price ?? 0)) + ((float) ($booking->addons_total ?? 0)), 2);
        $isEventAssistance = (string) $booking->property_type === 'event_assistance';
        $includedAdminMarginBase = $this->pricingCalculator->minimumOrderAdminMarginBase(
            (float) ($booking->base_price ?? 0),
            (string) $booking->property_type,
            $booking->minimum_order_applied,
        );
        $requiredWorkers = max(1, (int) ($booking->number_of_workers ?? 1));
        $usesWorkerAllowance = $this->pricingCalculator->usesWorkerTransportAllowance();
        $totalTravelFee = 0.0;
        $totalAdminMargin = 0.0;
        $primaryWorkerId = null;
        $primaryAcceptedAt = null;

        foreach ($acceptedAssignments as $assignment) {
            $workerRooms = $rooms->filter(
                fn (CleaningBookingRoom $room): bool => (int) ($room->assigned_worker_id ?? 0) === (int) $assignment->worker_id
            );

            $roomCount = $workerRooms->count();
            $roomsWeight = round((float) $workerRooms->sum(fn (CleaningBookingRoom $room): float => (float) $room->weight), 2);
            $serviceShare = $isEventAssistance
                ? round($subtotal / $requiredWorkers, 2)
                : ($roomsWeight > 0.0 && $totalRoomWeight > 0.0
                    ? round($subtotal * ($roomsWeight / $totalRoomWeight), 2)
                    : (! $finalizeBooking
                        ? round($subtotal / $requiredWorkers, 2)
                        : 0.0));

            $workerIncludedAdminMarginBase = $includedAdminMarginBase > 0.0 && $subtotal > 0.0
                ? round($includedAdminMarginBase * ($serviceShare / $subtotal), 2)
                : 0.0;
            $worker = $assignment->relationLoaded('worker') ? $assignment->worker : Worker::query()->find($assignment->worker_id);

            $travelFee = 0.0;
            $adminMargin = 0.0;
            $workerAmount = round($serviceShare, 2);

            if ($worker instanceof Worker && ($usesWorkerAllowance
                || ($booking->address_latitude !== null && $booking->address_longitude !== null))) {
                $pricing = $this->pricingCalculator->finalizedForWorker(
                    $serviceShare,
                    0.0,
                    $booking->address_latitude !== null ? (float) $booking->address_latitude : null,
                    $booking->address_longitude !== null ? (float) $booking->address_longitude : null,
                    $worker,
                    $workerIncludedAdminMarginBase,
                );

                $travelFee = (float) $pricing['travelFee'];
                $adminMargin = (float) $pricing['adminMargin'];
                $workerAmount = max(
                    0.0,
                    round($serviceShare + $travelFee - (float) ($pricing['includedAdminMargin'] ?? 0.0), 2),
                );
            }

            $assignment->forceFill([
                'room_count' => $roomCount,
                'rooms_weight' => $roomsWeight,
                'service_share_amount' => $serviceShare,
                'travel_fee' => $travelFee,
                'admin_margin_amount' => $adminMargin,
                'worker_amount' => $workerAmount,
                'currency' => (string) config('app.currency', 'SYP'),
            ])->save();

            $totalTravelFee += $travelFee;
            $totalAdminMargin += $adminMargin;

            if (
                $primaryAcceptedAt === null
                || $assignment->accepted_at === null
                || $assignment->accepted_at->lt($primaryAcceptedAt)
            ) {
                $primaryAcceptedAt = $assignment->accepted_at;
                $primaryWorkerId = (int) $assignment->worker_id;
            }
        }

        if ($finalizeBooking && $acceptedAssignments->isNotEmpty()) {
            $booking->forceFill([
                'status' => CleaningBookingStatus::WorkerAssigned,
                'specific_worker_offer_expires_at' => null,
                'worker_id' => $primaryWorkerId,
                'travel_fee' => round($totalTravelFee, 2),
                'admin_margin_amount' => round($totalAdminMargin, 2),
                'total_price' => round($acceptedAssignments->sum(
                    fn (CleaningBookingWorkerAssignment $assignment): float =>
                        (float) $assignment->worker_amount + (float) $assignment->admin_margin_amount
                ), 2),
                'travel_distance_km' => null,
                'is_pricing_final' => true,
            ])->save();
        } else {
            $provisionalPricing = $this->pricingCalculator->provisional(
                $subtotal,
                0.0,
                $includedAdminMarginBase,
                $requiredWorkers,
            );

            $booking->forceFill([
                'status' => CleaningBookingStatus::Pending,
                'worker_id' => null,
                'travel_fee' => (float) $provisionalPricing['travelFee'],
                'admin_margin_amount' => round((float) $provisionalPricing['adminMargin'], 2),
                'total_price' => round((float) $provisionalPricing['totalPrice'], 2),
                'travel_distance_km' => null,
                'is_pricing_final' => false,
            ])->save();
        }

        $updated = $booking->fresh([
            'customer',
            'worker.user',
            'preferredWorker.user',
            'rooms.assignedWorker.user',
            'workerAssignments.worker.user',
            'addons',
            'billingPolicy',
            'timeWarnings',
            'disputes',
        ]);

        $this->broadcastTeamUpdated($updated);

        return $updated;
    }

    public function teamSummary(CleaningBooking $booking): array
    {
        $booking = $booking->relationLoaded('workerAssignments') && $booking->relationLoaded('rooms')
            ? $booking
            : $booking->fresh(['rooms', 'workerAssignments']);

        $required = max(1, (int) ($booking->number_of_workers ?? 1));
        $accepted = $this->acceptedAssignmentsCollection($booking->id, $booking)->count();

        return [
            'cleaningBookingId' => $booking->id,
            'assignmentMode' => $this->resolveAssignmentMode($booking),
            'requiredWorkers' => $required,
            'acceptedWorkers' => $accepted,
            'remainingWorkers' => max(0, $required - $accepted),
            'startApprovedWorkers' => $booking->startApprovedWorkerCount(),
            'notStartApprovedWorkers' => $booking->notStartApprovedWorkerCount(),
            'isFulfilled' => $accepted >= $required,
            'status' => $booking->status?->value ?? $booking->status,
            'updatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{workerSlot:int, preferredWorkerId:?int, rooms:array<int, array{roomKey:string, roomType:string, roomSize:string}>, roomsWeight:float}>
     */
    public function exportPlannedWorkerRoomAssignments(CleaningBooking $booking): array
    {
        $rooms = $booking->relationLoaded('rooms')
            ? $booking->rooms
            : $booking->rooms()->orderBy('planned_worker_slot')->orderBy('room_key')->get();

        $grouped = [];

        foreach ($rooms as $room) {
            if ($room->planned_worker_slot === null) {
                continue;
            }

            $slot = (int) $room->planned_worker_slot;
            $grouped[$slot] ??= [
                'workerSlot' => $slot,
                'preferredWorkerId' => $room->planned_preferred_worker_id !== null ? (int) $room->planned_preferred_worker_id : null,
                'rooms' => [],
                'roomsWeight' => 0.0,
            ];

            $grouped[$slot]['rooms'][] = [
                'roomKey' => $room->room_key,
                'roomType' => $room->room_type,
                'roomSize' => (string) $room->room_size,
            ];
            $grouped[$slot]['roomsWeight'] = round($grouped[$slot]['roomsWeight'] + (float) $room->weight, 2);
        }

        ksort($grouped);

        return array_values($grouped);
    }

    private function repairMissingRoomPlan(CleaningBooking $booking): void
    {
        if (
            $this->resolveAssignmentMode($booking) !== CleaningAssignmentMode::OpenCount->value
            || (int) ($booking->number_of_workers ?? 1) <= 1
            || (string) $booking->property_type === 'event_assistance'
        ) {
            return;
        }

        $rooms = CleaningBookingRoom::query()
            ->where('cleaning_booking_id', $booking->id)
            ->lockForUpdate()
            ->get();

        if ($rooms->isEmpty() || $rooms->contains(fn (CleaningBookingRoom $room): bool => $room->planned_worker_slot !== null)) {
            return;
        }

        $plan = WorkerRoomAssignmentPlanner::plan(
            is_array($booking->property_details) ? $booking->property_details : [],
            null,
            CleaningAssignmentMode::OpenCount->value,
            max(1, (int) ($booking->number_of_workers ?? 1)),
            null,
        );

        if (($plan['errors'] ?? []) !== [] || ($plan['roomPlans'] ?? []) === []) {
            return;
        }

        foreach ($rooms as $room) {
            $plannedAssignment = $plan['roomPlans'][$room->room_key] ?? null;
            if (! is_array($plannedAssignment)) {
                continue;
            }

            $room->forceFill([
                'planned_worker_slot' => $plannedAssignment['workerSlot'] ?? null,
                'planned_preferred_worker_id' => $plannedAssignment['preferredWorkerId'] ?? null,
            ])->save();
        }
    }

    private function resolveAssignmentMode(CleaningBooking $booking): string
    {
        return $this->normalizeAssignmentMode(
            $booking->assignment_mode?->value ?? $booking->assignment_mode,
            $booking->preferred_worker_id,
            (int) ($booking->number_of_workers ?? 1),
        );
    }

    private function lockBooking(int $bookingId): CleaningBooking
    {
        return CleaningBooking::query()
            ->whereKey($bookingId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function ensureAcceptableBooking(CleaningBooking $booking, Worker $worker, bool $adminOverride = false): void
    {
        if (! $adminOverride) {
            if (! $booking->allowsSpecificWorker((int) $worker->id)
                || ($booking->specificWorkerIds() !== [] && ($booking->isSpecificWorkerOfferExpired()
                    || $booking->rejections()->where('worker_id', $worker->id)->exists()))) {
                throw new InvalidArgumentException('Booking is reserved for selected workers or the offer has expired.');
            }

        }

        if ($booking->status === CleaningBookingStatus::Cancelled || $booking->status === CleaningBookingStatus::Completed) {
            throw new InvalidArgumentException('Booking cannot be accepted in current status.');
        }

        if (! in_array($booking->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)) {
            throw new InvalidArgumentException('Booking cannot be accepted in current status.');
        }

        if (! $adminOverride) {
            if ($booking->assignment_mode instanceof CleaningAssignmentMode && $booking->assignment_mode === CleaningAssignmentMode::PreferredWorker && (int) $booking->preferred_worker_id !== $worker->id) {
                throw new InvalidArgumentException('Booking is reserved for a different preferred worker.');
            }

            if ($booking->preferred_worker_id !== null && $booking->assignment_mode === null && (int) $booking->preferred_worker_id !== $worker->id && (int) ($booking->number_of_workers ?? 1) === 1) {
                throw new InvalidArgumentException('Booking is reserved for a different preferred worker.');
            }

            if (
                $booking->gender_preference !== null
                && (string) $booking->gender_preference->value !== 'any'
                && $worker->gender !== $booking->gender_preference->value
            ) {
                throw new InvalidArgumentException('Booking gender preference does not match worker profile.');
            }

            if ($worker->home_address === null || mb_trim($worker->home_address) === '') {
                throw new InvalidArgumentException('Worker home location is required before accepting bookings.');
            }

            if ($worker->home_latitude === null || $worker->home_longitude === null) {
                throw new InvalidArgumentException('Worker home location is required before accepting bookings.');
            }

            if ($booking->address_latitude === null || $booking->address_longitude === null) {
                throw new InvalidArgumentException('Customer location coordinates are required before accepting bookings.');
            }

        }

        if ($this->isTeamFulfilled($booking) && $this->acceptedAssignmentForWorker($booking->id, $worker->id) === null) {
            throw new InvalidArgumentException('Booking already has the required number of workers.');
        }
    }

    private function isTeamFulfilled(CleaningBooking $booking): bool
    {
        $required = max(1, (int) ($booking->number_of_workers ?? 1));
        $accepted = $this->acceptedAssignmentsCollection($booking->id, $booking)->count();

        return $accepted >= $required;
    }

    private function acceptedAssignmentForWorker(int $bookingId, int $workerId): ?CleaningBookingWorkerAssignment
    {
        return CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $bookingId)
            ->where('worker_id', $workerId)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->first();
    }

    /**
     * @return EloquentCollection<int, CleaningBookingWorkerAssignment>
     */
    private function acceptedAssignmentsCollection(int $bookingId, ?CleaningBooking $booking = null): EloquentCollection
    {
        if ($booking !== null && $booking->relationLoaded('workerAssignments')) {
            return $booking->workerAssignments->filter(
                static fn (CleaningBookingWorkerAssignment $assignment): bool => in_array($assignment->status, CleaningBookingWorkerAssignmentStatus::acceptedStatuses(), true)
            )->values();
        }

        return CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $bookingId)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->get();
    }

    /**
     * @return array<int, int>
     */
    private function acceptedAssignmentWorkerIds(int $bookingId): array
    {
        return $this->acceptedAssignmentsCollection($bookingId)
            ->pluck('worker_id')
            ->map(static fn (mixed $workerId): int => (int) $workerId)
            ->all();
    }

    /**
     * @param  array<int, mixed>|null  $roomIds
     */
    private function claimRoomsForWorker(CleaningBooking $booking, int $workerId, ?array $roomIds, CleaningBookingRoomAssignmentSource $source): void
    {
        $query = CleaningBookingRoom::query()
            ->where('cleaning_booking_id', $booking->id)
            ->lockForUpdate();

        if ($roomIds !== null) {
            $roomIds = array_values(array_unique(array_map('intval', $roomIds)));
            $query->whereIn('id', $roomIds);
        } else {
            $query->whereNull('assigned_worker_id');
        }

        $rooms = $query->get();

        if ($roomIds !== null && $rooms->count() !== count($roomIds)) {
            throw new InvalidArgumentException('One or more rooms do not belong to this booking.');
        }

        foreach ($rooms as $room) {
            if ($room->assigned_worker_id !== null && (int) $room->assigned_worker_id !== $workerId) {
                throw new InvalidArgumentException('One or more rooms are already assigned to another worker.');
            }

            $room->forceFill([
                'assigned_worker_id' => $workerId,
                'assignment_source' => $source,
            ])->save();
        }
    }

    /**
     * @param  EloquentCollection<int, CleaningBookingRoom>  $rooms
     * @param  EloquentCollection<int, CleaningBookingWorkerAssignment>  $acceptedAssignments
     */
    private function autoBalanceUnassignedRooms(EloquentCollection $rooms, EloquentCollection $acceptedAssignments): void
    {
        $unassignedRooms = $rooms
            ->whereNull('assigned_worker_id')
            ->sortByDesc(fn (CleaningBookingRoom $room): float => (float) $room->weight)
            ->values();

        if ($unassignedRooms->isEmpty() || $acceptedAssignments->isEmpty()) {
            return;
        }

        $assignedWeights = $acceptedAssignments
            ->mapWithKeys(fn (CleaningBookingWorkerAssignment $assignment): array => [
                (int) $assignment->worker_id => round((float) $rooms
                    ->where('assigned_worker_id', (int) $assignment->worker_id)
                    ->sum(fn (CleaningBookingRoom $room): float => (float) $room->weight), 2),
            ])
            ->all();

        $trustScores = Worker::query()
            ->whereIn('id', array_keys($assignedWeights))
            ->pluck('trust_score', 'id')
            ->map(fn (mixed $score): int => (int) $score)
            ->all();

        foreach ($unassignedRooms as $room) {
            $workerIds = array_keys($assignedWeights);
            usort($workerIds, static function (int $leftWorkerId, int $rightWorkerId) use ($assignedWeights, $trustScores): int {
                $weightComparison = $assignedWeights[$leftWorkerId] <=> $assignedWeights[$rightWorkerId];
                if ($weightComparison !== 0) {
                    return $weightComparison;
                }

                $trustComparison = ($trustScores[$rightWorkerId] ?? 0) <=> ($trustScores[$leftWorkerId] ?? 0);
                if ($trustComparison !== 0) {
                    return $trustComparison;
                }

                return $leftWorkerId <=> $rightWorkerId;
            });

            $targetWorkerId = (int) $workerIds[0];

            CleaningBookingRoom::query()
                ->whereKey($room->id)
                ->update([
                    'assigned_worker_id' => $targetWorkerId,
                    'assignment_source' => CleaningBookingRoomAssignmentSource::Auto->value,
                ]);

            $assignedWeights[$targetWorkerId] = round($assignedWeights[$targetWorkerId] + (float) $room->weight, 2);
        }
    }

    private function broadcastTeamUpdated(CleaningBooking $booking): void
    {
        BroadcastAfterResponse::send(new CleaningBookingTeamUpdated(
            $booking->id,
            $this->teamSummary($booking),
        ));
    }

    /**
     * @param  EloquentCollection<int, CleaningBookingRoom>  $rooms
     * @param  EloquentCollection<int, CleaningBookingWorkerAssignment>  $acceptedAssignments
     */
    private function applyPlannedAssignmentsToAcceptedWorkers(
        CleaningBooking $booking,
        EloquentCollection $rooms,
        EloquentCollection $acceptedAssignments,
        bool $preserveExistingRooms = false,
    ): void {
        $slotWorkerMap = $this->slotWorkerMap($booking, $acceptedAssignments);

        if ($slotWorkerMap === []) {
            return;
        }

        // Automatic assignments may be reshuffled while the team is still
        // being formed. Explicit customer, worker or admin choices are never
        // overwritten. This lets trust score decide only the small unavoidable
        // imbalance between otherwise balanced worker slots.
        foreach ($rooms as $room) {
            $source = $room->assignment_source?->value ?? $room->assignment_source;
            if (
                ! $preserveExistingRooms
                && $room->planned_worker_slot !== null
                && $source === CleaningBookingRoomAssignmentSource::Auto->value
            ) {
                $room->forceFill([
                    'assigned_worker_id' => null,
                    'assignment_source' => null,
                ])->save();
            }
        }

        foreach ($rooms as $room) {
            if ($room->assigned_worker_id !== null || $room->planned_worker_slot === null) {
                continue;
            }

            $workerId = $slotWorkerMap[(int) $room->planned_worker_slot] ?? null;
            if ($workerId === null) {
                continue;
            }

            $room->forceFill([
                'assigned_worker_id' => $workerId,
                'assignment_source' => CleaningBookingRoomAssignmentSource::Auto,
            ])->save();
        }
    }

    /**
     * @param  EloquentCollection<int, CleaningBookingWorkerAssignment>  $acceptedAssignments
     * @return array<int, int>
     */
    private function slotWorkerMap(CleaningBooking $booking, EloquentCollection $acceptedAssignments): array
    {
        if ($acceptedAssignments->isEmpty()) {
            return [];
        }

        if ($this->resolveAssignmentMode($booking) === CleaningAssignmentMode::PreferredWorker->value) {
            $preferredWorkerId = $booking->preferred_worker_id !== null ? (int) $booking->preferred_worker_id : null;

            foreach ($acceptedAssignments as $assignment) {
                if ($preferredWorkerId !== null && (int) $assignment->worker_id === $preferredWorkerId) {
                    return [1 => (int) $assignment->worker_id];
                }
            }
        }

        $workerIds = $acceptedAssignments
            ->pluck('worker_id')
            ->map(static fn (mixed $workerId): int => (int) $workerId)
            ->all();
        $trustScores = Worker::query()
            ->whereIn('id', $workerIds)
            ->pluck('trust_score', 'id')
            ->map(fn (mixed $score): int => (int) $score)
            ->all();

        $orderedAssignments = $acceptedAssignments
            ->sort(static function (CleaningBookingWorkerAssignment $left, CleaningBookingWorkerAssignment $right) use ($trustScores): int {
                $leftTrust = $trustScores[(int) $left->worker_id] ?? 0;
                $rightTrust = $trustScores[(int) $right->worker_id] ?? 0;

                if ($leftTrust !== $rightTrust) {
                    return $rightTrust <=> $leftTrust;
                }

                $leftAcceptedAt = $left->accepted_at?->getTimestamp() ?? 0;
                $rightAcceptedAt = $right->accepted_at?->getTimestamp() ?? 0;

                if ($leftAcceptedAt !== $rightAcceptedAt) {
                    return $leftAcceptedAt <=> $rightAcceptedAt;
                }

                return $left->id <=> $right->id;
            })
            ->values();

        $slotWeights = CleaningBookingRoom::query()
            ->where('cleaning_booking_id', $booking->id)
            ->whereNotNull('planned_worker_slot')
            ->get(['planned_worker_slot', 'weight'])
            ->groupBy('planned_worker_slot')
            ->map(fn ($slotRooms): float => round((float) $slotRooms->sum('weight'), 2))
            ->all();

        $slots = array_map('intval', array_keys($slotWeights));
        usort($slots, static function (int $leftSlot, int $rightSlot) use ($slotWeights): int {
            $weightComparison = ($slotWeights[$rightSlot] ?? 0.0) <=> ($slotWeights[$leftSlot] ?? 0.0);
            if ($weightComparison !== 0) {
                return $weightComparison;
            }

            return $leftSlot <=> $rightSlot;
        });

        if ($slots === []) {
            $slots = range(1, $orderedAssignments->count());
        }

        $mapping = [];
        foreach ($orderedAssignments as $index => $assignment) {
            $slot = $slots[$index] ?? null;
            if ($slot === null) {
                break;
            }

            $mapping[$slot] = (int) $assignment->worker_id;
        }

        return $mapping;
    }
}
