<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Support;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\Disputes\DisputeResource;
use App\Enums\DisputeStatus;
use App\Models\Worker;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus as AssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Models\CleaningBookingWorkerRejection;
use Modules\Cleaning\Services\CleaningV3CashSettlementService;
use Modules\Cleaning\Services\CleaningBookingReviewService;

/** Existing execution identities, never parent totals attributed to an individual. */
final class WorkerDashboardHistory
{
    private static function sessionAssignments(Worker $worker): Builder
    {
        return CleaningBookingSessionWorkerAssignment::query()
            ->where('worker_id', $worker->id)
            ->where(fn (Builder $q) => $q->whereIn('status', AssignmentStatus::acceptedValues())->orWhereNotNull('accepted_at'))
            ->whereHas('session', fn (Builder $session) => $session->where('status', '!=', 'superseded')
                ->whereHas('booking', fn (Builder $booking) => $booking
                    ->where(fn (Builder $q) => $q->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3')
                        ->orWhere('property_type', 'event_assistance')
                        ->orWhereHas('sessions', fn (Builder $current) => $current->where('status', '!=', 'superseded'), '=', 1))));
    }

    private static function historicalBookings(Worker $worker): Builder
    {
        return CleaningBooking::query()->whereDoesntHave('sessions')
            ->where(fn (Builder $q) => $q->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3'))
            ->where(fn (Builder $q) => $q->where('worker_id', $worker->id)
                ->orWhereHas('workerAssignments', fn (Builder $assignment) => $assignment->where('worker_id', $worker->id)
                    ->where(fn (Builder $state) => $state->whereIn('status', AssignmentStatus::acceptedValues())->orWhereNotNull('accepted_at'))));
    }

    /** Count completed work records, not the unmaintained historical Worker counter. */
    public static function completedCount(Worker $worker): int
    {
        return self::sessionAssignments($worker)->whereHas('session', fn (Builder $q) => $q->where('status', 'completed'))
            ->where(fn (Builder $q) => $q->where('status', AssignmentStatus::Completed->value)
                ->orWhere(fn (Builder $actual) => $actual->whereNotNull('accepted_at')->whereNotNull('work_started_at')))
            ->distinct()->count('cleaning_booking_session_id')
            + self::historicalBookings($worker)->where('status', 'completed')
                ->where(fn (Builder $q) => $q
                    ->whereHas('workerAssignments', fn (Builder $a) => $a->where('worker_id', $worker->id)
                        ->where('status', AssignmentStatus::Completed->value))
                    ->orWhere(fn (Builder $direct) => $direct->where('worker_id', $worker->id)
                        ->whereDoesntHave('workerAssignments', fn (Builder $a) => $a->where('worker_id', $worker->id))))
                ->count();
    }

    /**
     * Booking-level decisions, not offer impressions or fault attribution.
     * Historical multi-session bookings count once; superseded executions
     * and duplicate parent projections do not become additional decisions.
     */
    public static function performance(Worker $worker): array
    {
        abort_unless(CleaningBookingResource::canViewAny(), 403);

        $sessionIds = self::sessionAssignments($worker)->distinct()->pluck('cleaning_booking_session_id');
        $legacy = self::historicalBookings($worker)
            ->where(fn (Builder $q) => $q
                ->whereHas('workerAssignments', fn (Builder $a) => $a->where('worker_id', $worker->id)
                    ->where(fn (Builder $s) => $s->whereIn('status', AssignmentStatus::acceptedValues())->orWhereNotNull('accepted_at')))
                ->orWhere(fn (Builder $direct) => $direct->where('worker_id', $worker->id)
                    ->whereDoesntHave('workerAssignments', fn (Builder $a) => $a->where('worker_id', $worker->id))
                    ->where(fn (Builder $state) => $state->whereNotIn('status', ['pending', 'cancelled'])
                        ->orWhereNotNull('work_started_at'))));
        $legacyIds = $legacy->pluck('id');
        $bookingIds = $legacyIds->merge(\Modules\Cleaning\Models\CleaningBookingSession::query()
            ->whereIn('id', $sessionIds)->pluck('cleaning_booking_id'))->unique()->values();

        // The rejection register also records withdrawals after acceptance.
        // A previously accepted booking remains an accepted decision.
        $rejected = CleaningBookingWorkerRejection::query()->where('worker_id', $worker->id)
            ->whereNotIn('cleaning_booking_id', $bookingIds)
            ->whereHas('booking')->distinct()->count('cleaning_booking_id');
        $accepted = $bookingIds->count();
        $cancelled = CleaningBooking::query()->whereIn('id', $bookingIds)->where('status', 'cancelled')->count();
        $decisions = $accepted + $rejected;

        return [
            'accepted' => $accepted,
            'rejected' => $rejected,
            'cancelled' => $cancelled,
            'acceptance_rate' => $decisions > 0 ? round(100 * $accepted / $decisions, 1) : null,
            'cancellation_rate' => $accepted > 0 ? round(100 * $cancelled / $accepted, 1) : null,
            'open_disputes' => DisputeResource::canViewAny() ? DisputeResource::getEloquentQuery()
                ->whereIn('booking_type', ['cleaning_booking', CleaningBooking::class])
                ->whereIn('booking_id', $bookingIds)
                ->whereIn('status', [DisputeStatus::Open->value, DisputeStatus::UnderReview->value])
                ->where(fn (Builder $q) => $q->whereNull('cleaning_booking_session_id')
                    ->orWhereIn('cleaning_booking_session_id', $sessionIds))->count() : null,
        ];
    }

    public static function rows(Worker $worker, bool $finance = false): array
    {
        abort_unless(CleaningBookingResource::canViewAny(), 403);
        if ($finance) {
            abort_unless(CleaningV3CashSettlementService::authorized(), 403);
        }

        $sessions = self::sessionAssignments($worker)
            ->with(['session.booking.supervisorAssignments.supervisor'])
            ->orderByDesc('id')->limit(50)->get();
        $rows = [];
        foreach ($sessions as $assignment) {
            $session = $assignment->session;
            $booking = $session->booking;
            if (! CleaningBookingResource::canView($booking)) {
                continue;
            }
            $daily = $booking->contract_version === 'v3' && ! $booking->isEventAssistanceBooking();
            $row = self::base($booking, $assignment, $session, $daily);
            if (! $finance) {
                $row += self::review($booking, $worker, $session);
            }
            if ($finance) {
                $earning = $daily && $session->status->value === 'completed' && $assignment->work_started_at !== null
                    ? app(CleaningV3CashSettlementService::class)->adminWorkerEarning((int) $assignment->id, $worker) : null;
                $row += self::amounts($assignment, $daily ? ($earning['reconciliationState'] ?? 'unavailable') : 'legacy', $earning);
            }
            $rows[] = $row;
        }
        $legacy = self::historicalBookings($worker)->with(['supervisorAssignments.supervisor',
            'workerAssignments' => fn ($q) => $q->where('worker_id', $worker->id)])
            ->orderByDesc('id')->limit(50)->get();
        foreach ($legacy as $booking) {
            if (! CleaningBookingResource::canView($booking)) {
                continue;
            }
            $assignment = $booking->workerAssignments->first();
            $row = self::base($booking, $assignment, null, false);
            if (! $finance) {
                $row += self::review($booking, $worker);
            }
            if ($finance) {
                $row += self::amounts($assignment, 'legacy', null);
            }
            $rows[] = $row;
        }
        usort($rows, fn (array $a, array $b): int => strcmp($b['scheduled'], $a['scheduled']));
        return array_slice($rows, 0, 50);
    }

    private static function base(CleaningBooking $booking, mixed $assignment, mixed $session, bool $daily): array
    {
        $execution = $session ?? $booking;
        $supervisor = $booking->supervisorAssignments->whereNull('released_at')->sortByDesc('id')->first();
        return [
            'booking_id' => $booking->id,
            'booking_number' => $booking->booking_number ?: '#'.$booking->id,
            'booking_type' => app(CleaningBookingReviewService::class)->isGroup($booking) ? 'group' : 'individual',
            'worker_status' => self::value($assignment?->status ?? $execution->status),
            'source' => $daily ? 'daily_history' : 'legacy_history',
            'assignment_id' => $assignment?->id,
            'execution_id' => $session?->id,
            'scheduled' => trim(($execution->scheduled_date?->format('Y-m-d') ?? '').' '.substr((string) $execution->scheduled_time, 0, 5)),
            'assignment_status' => self::value($assignment?->status),
            'execution_status' => self::value($execution->status),
            'supervisor' => $supervisor?->supervisor?->name,
            'started' => $assignment?->work_started_at?->format('Y-m-d H:i'),
            'finished' => $assignment?->work_finished_at?->format('Y-m-d H:i'),
            'released' => $session !== null ? $assignment?->released_at?->format('Y-m-d H:i') : null,
        ];
    }

    private static function value(mixed $status): ?string
    {
        return $status instanceof BackedEnum ? $status->value : $status;
    }

    private static function review(CleaningBooking $booking, Worker $worker, ?\Modules\Cleaning\Models\CleaningBookingSession $session = null): array
    {
        $review = app(CleaningBookingReviewService::class)->workerReview($booking, $worker, $session);
        return [
            'review_scope' => $review['scope'] ?? null,
            'review_rating' => $review['rating'] ?? null,
            'review_comment' => $review['comment'] ?? null,
        ];
    }

    private static function amounts(mixed $assignment, string $state, ?array $earning): array
    {
        return [
            'recorded_amount' => self::money($assignment, 'worker_amount'),
            'recorded_commission' => self::money($assignment, 'admin_margin_amount'),
            'settled_entitlement' => $earning['amountSyp'] ?? null,
            'settlement_state' => $state,
        ];
    }

    private static function money(mixed $assignment, string $field): ?string
    {
        $value = $assignment?->getRawOriginal($field);
        return $assignment?->currency === 'SYP' && $value !== null
            && preg_match('/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D', (string) $value)
            ? bcadd((string) $value, '0', 2) : null;
    }
}
