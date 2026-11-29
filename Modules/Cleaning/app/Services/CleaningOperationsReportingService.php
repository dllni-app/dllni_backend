<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

final class CleaningOperationsReportingService
{
    public function totalBookings(): int
    {
        return CleaningBooking::query()->count();
    }

    /**
     * Execution sessions count child sessions when they exist and falls back to
     * one execution session for legacy/single-day bookings without child rows.
     */
    public function totalExecutionSessions(): int
    {
        return CleaningBookingSession::query()->whereNotIn('status', ['superseded', 'cancelled', 'skipped'])->count()
            + CleaningBooking::query()->whereDoesntHave('sessions')->where('status', '!=', 'cancelled')->count();
    }

    public function scheduledExecutionSessionsForDay(CarbonInterface|string|null $day = null): int
    {
        $date = $this->dateString($day);

        return CleaningBookingSession::query()
            ->whereDate('scheduled_date', $date)
            ->whereNotIn('status', ['cancelled', 'skipped', 'superseded'])
            ->count()
            + CleaningBooking::query()
                ->whereDoesntHave('sessions')
                ->whereDate('scheduled_date', $date)
                ->where('status', '!=', 'cancelled')
                ->count();
    }

    public function scheduledBookingsForDay(CarbonInterface|string|null $day = null): int
    {
        return $this->scheduledBookingsQuery(CleaningBooking::query(), $day)->count();
    }

    public function scheduledBookingsQuery(Builder $query, CarbonInterface|string|null $day = null): Builder
    {
        $date = $this->dateString($day);
        return $query->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($date): void {
                $q->whereHas('sessions', fn (Builder $sessions) => $sessions->whereDate('scheduled_date', $date)
                    ->whereNotIn('status', ['cancelled', 'skipped', 'superseded']))
                    ->orWhere(fn (Builder $legacy) => $legacy->whereDoesntHave('sessions')->whereDate('scheduled_date', $date));
            });
    }

    public function searchingBookings(): int
    {
        return $this->searchingBookingsQuery(CleaningBooking::query())->count();
    }

    /** Persisted operational holds only. This is not a customer payment status. */
    public function heldBookingsQuery(Builder $query): Builder
    {
        return $query->where('contract_version', 'v3')
            ->where('property_details->v3_admission_hold', true)
            ->whereNotIn('status', ['completed', 'cancelled', 'partially_completed']);
    }

    /** The former V3 shortage board is a booking filter, not a separate workflow. */
    public function understaffedBookingsQuery(Builder $query): Builder
    {
        $ids = array_values($this->openV3DispatchBookings(includeReschedule: true));
        CleaningBooking::query()
            ->where(fn (Builder $q): Builder => $q->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3'))
            ->whereIn('status', ['pending', 'worker_assigned'])
            ->with('sessions.workerAssignments')
            ->chunkById(200, function ($bookings) use (&$ids): void {
                $team = app(CleaningBookingTeamPresentation::class);
                foreach ($bookings as $booking) {
                    if ($booking->sessions->isNotEmpty() && $team->displaySession($booking, preferLoaded: true) === null) {
                        continue;
                    }
                    if ($team->counts($booking, preferLoaded: true)['remaining'] > 0) {
                        $ids[] = $booking->id;
                    }
                }
            });

        return $query->whereIn('cleaning_bookings.id', array_unique($ids));
    }

    /** Reuse supervisor eligibility/locking rules; never make a new assignment here. */
    public function supervisorReviewBookingsQuery(Builder $query): Builder
    {
        $ids = [];
        $assignment = app(CleaningSupervisorAssignmentService::class);
        CleaningBooking::query()->operationallyAdmitted()
            ->whereNotIn('status', ['completed', 'cancelled', 'partially_completed'])
            ->whereDoesntHave('supervisorAssignments', fn (Builder $q): Builder => $q->where('active_slot', 1)->whereNull('released_at'))
            ->chunkById(200, function ($bookings) use (&$ids, $assignment): void {
                foreach ($bookings as $booking) {
                    if ($assignment->isEligible($booking) && ! $assignment->isExecutionLocked($booking)) {
                        $ids[] = $booking->id;
                    }
                }
            });

        return $query->operationallyAdmitted()->where(fn (Builder $review): Builder => $review
            ->whereIn('cleaning_bookings.id', $ids)
            ->orWhere(fn (Builder $active): Builder => $active
                ->whereNotIn('status', ['completed', 'cancelled', 'partially_completed'])
                ->where(fn (Builder $supervised): Builder => $supervised
                    ->whereHas('sessions', fn (Builder $session): Builder => $session
                        ->where('supervision_mode', CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR)
                        ->where('status', CleaningBookingSessionStatus::AwaitingStartVerification->value))
                    ->orWhere(fn (Builder $legacy): Builder => $legacy->whereDoesntHave('sessions')
                        ->where('supervised_state', 'verification_pending')))));
    }

    /**
     * Read-only review queue, not a payable or funding determination.
     * Call only within the existing financial authorization boundary.
     */
    public function financialReviewBookingsQuery(Builder $query): Builder
    {
        $ids = [];
        $exposure = app(CleaningBookingFinancialExposureService::class);
        $audit = app(CleaningSettledVisitFundingAuditService::class);
        CleaningBooking::query()
            ->where(fn (Builder $q): Builder => $q
                ->whereNotNull('property_details->_time_period_v2')
                ->orWhereHas('sessions', fn (Builder $s): Builder => $s->where('payment_status', 'settled'))
                ->orWhere(fn (Builder $held): Builder => $this->heldBookingsQuery($held))
                ->orWhere(fn (Builder $v3): Builder => $v3->where('contract_version', 'v3')
                    ->whereHas('sessions', fn (Builder $s): Builder => $s->where('status', 'completed')
                        ->where(fn (Builder $payment): Builder => $payment->whereNull('payment_status')->orWhere('payment_status', '!=', 'settled')))))
            ->chunkById(200, function ($bookings) use (&$ids, $exposure, $audit): void {
                foreach ($bookings as $booking) {
                    if (($booking->contract_version !== 'v3' && ($exposure->forBooking($booking)['gap'] ?? 0) > 0)
                        || $audit->unresolved($booking) !== []
                        || $this->requiresFundingReview($booking)
                        || ($booking->contract_version === 'v3' && $booking->sessions()->where('status', 'completed')
                            ->where(fn (Builder $payment): Builder => $payment->whereNull('payment_status')->orWhere('payment_status', '!=', 'settled'))->exists())) {
                        $ids[] = $booking->id;
                    }
                }
            });

        return $query->whereIn('cleaning_bookings.id', $ids);
    }

    private function requiresFundingReview(CleaningBooking $booking): bool
    {
        if ($booking->contract_version !== 'v3' || data_get($booking->property_details, 'v3_admission_hold') !== true) {
            return false;
        }
        foreach ($booking->sessions()->whereNotIn('status', CleaningBookingSessionStatus::terminalValues())->get() as $session) {
            try {
                $funding = app(CleaningV3OperationalFundingService::class)->requirement($booking, $session);
                if (! $funding['verified'] && ! ($funding['cashPricePayable'] ?? false)) {
                    return true;
                }
            } catch (\DomainException) {
                // Invalid/unresolvable quotes stay in operational review;
                // do not infer a financial obligation from malformed data.
            }
        }
        return false;
    }

    public function pendingScheduleChangesQuery(Builder $query): Builder
    {
        return $query->whereHas('scheduleChangeRequests', fn (Builder $q): Builder => $q->where('status', 'pending'));
    }

    public function preparationReviewBookingsQuery(Builder $query): Builder
    {
        return $query->whereNotIn('status', ['completed', 'cancelled', 'partially_completed'])
            ->where(fn (Builder $q): Builder => $q
                ->whereHas('materialKit', fn (Builder $kit): Builder => $kit->where('status', '!=', 'received'))
                ->orWhereExists(fn ($asset) => $asset->selectRaw('1')->from('cleaning_equipment_reservations')
                    ->whereColumn('cleaning_equipment_reservations.cleaning_booking_id', 'cleaning_bookings.id')
                    ->whereIn('status', ['reserved', 'handed_over'])));
    }

    public function pendingPriceChangesQuery(Builder $query): Builder
    {
        return $query->whereIn('cleaning_bookings.id', \Modules\Cleaning\Models\CleaningBookingPriceAdjustmentRequest::query()
            ->where('status', \Modules\Cleaning\Enums\CleaningPriceAdjustmentRequestStatus::Pending->value)->select('cleaning_booking_id'));
    }

    public function customerIncidentBookingsQuery(Builder $query): Builder
    {
        return $query->whereIn('cleaning_bookings.id', \Modules\Cleaning\Models\CleaningCustomerIncident::query()->select('booking_id'));
    }

    public function pendingExtensionsQuery(Builder $query): Builder
    {
        return $query->whereNotIn('status', ['completed', 'cancelled', 'partially_completed'])
            ->where(fn (Builder $q): Builder => $q
                ->whereHas('timeWarnings', fn (Builder $warning): Builder => $warning
                    ->where('customer_response', \Modules\Cleaning\Enums\CleaningTimeWarningResponse::ExtendTime->value)
                    ->whereNull('worker_responded_at')->whereNull('worker_response'))
                ->orWhere(fn (Builder $v3): Builder => $v3->where('contract_version', 'v3')
                    ->whereHas('sessions', fn (Builder $session): Builder => $session
                        ->whereNotIn('status', CleaningBookingSessionStatus::terminalValues())
                        ->whereExists(fn ($extension) => $extension->selectRaw('1')
                            ->from('cleaning_v3_live_extension_quotes')
                            ->whereColumn('cleaning_booking_session_id', 'cleaning_booking_sessions.id')
                            ->whereIn('status', ['customer_confirmed', 'crew_approved'])
                            ->where('expires_at', '>', now('UTC'))))));
    }

    /** Actionable populations, counted as bookings rather than case/session rows. */
    public function needsAttentionQuery(Builder $query, bool $includeFinance = false, bool $includeSchedule = false): Builder
    {
        $dispatchBookings = array_unique(array_values($this->openV3DispatchBookings(includeReschedule: true)));

        return $query->where(function (Builder $attention) use ($dispatchBookings, $includeFinance, $includeSchedule): void {
            $attention->where(fn (Builder $held): Builder => $this->heldBookingsQuery($held))
                ->orWhereIn('id', $dispatchBookings)
                ->orWhereHas('disputes', fn (Builder $disputes): Builder => $disputes->whereIn('status', [
                    \App\Enums\DisputeStatus::Open->value, \App\Enums\DisputeStatus::UnderReview->value,
                ]))
                ->orWhereExists(fn ($cases) => $cases->selectRaw('1')->from('support_cases')
                    ->whereColumn('support_cases.booking_id', 'cleaning_bookings.id')
                    ->where('support_cases.booking_type', CleaningBooking::class)
                    ->where('support_cases.kind', \App\Enums\SupportCaseKind::Complaint->value)
                    ->whereIn('support_cases.status', \App\Enums\SupportCaseStatus::activeValues()))
                ->orWhereHas('sessions.workerAssignments', fn (Builder $assignment): Builder => $assignment
                    ->whereNull('attendance_resolved_at')
                    ->where(fn (Builder $reported): Builder => $reported->whereNotNull('late_reported_at')->orWhereNotNull('no_travel_reported_at')))
                ->orWhere(fn (Builder $supervisor): Builder => $this->supervisorReviewBookingsQuery($supervisor))
                ->orWhere(fn (Builder $preparation): Builder => $this->preparationReviewBookingsQuery($preparation))
                ->orWhere(fn (Builder $price): Builder => $this->pendingPriceChangesQuery($price))
                ->orWhere(fn (Builder $extension): Builder => $this->pendingExtensionsQuery($extension));
            if ($includeFinance) {
                $attention->orWhere(fn (Builder $financial): Builder => $this->financialReviewBookingsQuery($financial));
            }
            if ($includeSchedule) {
                $attention->orWhere(fn (Builder $schedule): Builder => $this->pendingScheduleChangesQuery($schedule));
            }
        });
    }

    public function searchingBookingsQuery(Builder $query): Builder
    {
        $ids = array_unique(array_values($this->openV3DispatchBookings()));

        return $query->where(function (Builder $scope) use ($ids): void {
            $scope->whereIn('id', $ids)->orWhere(function (Builder $legacy): void {
                $legacy->where(function (Builder $contracts): void {
                    $contracts->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3');
                })->where('status', 'pending')->whereNotNull('search_started_at');
            });
        });
    }

    /**
     * @return array<int, int> Dispatch ID => exact booking ID.
     * Reschedule-required work belongs on the shortage board, but not in the
     * active-search indicator. Both use the same admission and dispatch rules.
     */
    public function openV3DispatchBookings(bool $includeReschedule = false): array
    {
        // Count actual open searches, including zero accepted workers.
        // The projection is also used by the dispatch endpoint and UI.
        $ids = [];
        $statuses = $includeReschedule
            ? ['searching', 'escalated', 'reschedule_required']
            : ['searching', 'escalated'];
        \Modules\Cleaning\Models\CleaningV3VisitDispatch::query()
            ->whereNull('resolved_at')
            ->whereHas('session', fn (Builder $q) => $q->whereIn('status', ['scheduled', 'worker_assigned']))
            ->whereHas('session.booking', fn (Builder $q) => $q->where('contract_version', 'v3')->operationallyAdmitted())
            ->with('session.booking')->chunkById(200, function ($records) use (&$ids, $statuses): void {
                foreach ($records as $record) {
                    $visit = $record->session;
                    if ($this->openDispatchProjection($visit, $statuses) !== null) {
                        $ids[(int) $record->id] = (int) $visit->cleaning_booking_id;
                    }
                }
            });

        return $ids;
    }

    private function openDispatchProjection(?CleaningBookingSession $visit, array $statuses): ?array
    {
        if ($visit === null || $visit->booking?->contract_version !== 'v3'
            || ! app(CleaningV3OperationalAdmissionPolicy::class)->approved($visit->booking, $visit)) {
            return null;
        }
        $dispatch = app(CleaningV3VisitDispatchService::class)->project($visit);
        return $dispatch['resolvedAt'] === null && $dispatch['remainingWorkers'] > 0
            && in_array($dispatch['dispatchStatus'], $statuses, true) ? $dispatch : null;
    }

    /** Exact former board information, now available on the booking itself. */
    public function dispatchReviewRows(CleaningBooking $booking): array
    {
        if ($booking->contract_version !== 'v3') {
            return [];
        }
        $rows = [];
        $records = \Modules\Cleaning\Models\CleaningV3VisitDispatch::query()
            ->whereNull('resolved_at')
            ->whereHas('session', fn (Builder $q): Builder => $q->where('cleaning_booking_id', $booking->id))
            ->with('session.booking')->orderBy('deadline_at')->get();
        foreach ($records as $record) {
            $visit = $record->session;
            $projection = $this->openDispatchProjection($visit, ['searching', 'escalated', 'reschedule_required']);
            if ($projection === null) {
                continue;
            }
            $rows[] = [
                'sequence' => $visit->sequence,
                'appointment' => $visit->scheduled_date?->toDateString().' '.mb_substr((string) $visit->scheduled_time, 0, 5),
                'team' => $projection['acceptedWorkers'].' / '.$projection['requiredWorkers'],
                'status' => $projection['dispatchStatus'],
                'deadline' => $record->deadline_at?->format('Y-m-d H:i'),
                'escalation' => $record->escalated_at?->format('Y-m-d H:i'),
            ];
        }
        return $rows;
    }

    /** Verified physical receipts only; do not confuse customer cash with company receipts. */
    public function verifiedCashForDay(CarbonInterface|string|null $day = null): array
    {
        $date = $this->dateString($day);
        $treasury = DB::table('cleaning_v3_cash_movements')->where('kind', 'collection')
            ->where('status', 'posted')->whereNotNull('verified_by')->whereColumn('verified_by', '!=', 'recorded_by')
            ->whereDate('verified_at', $date)->sum('amount');
        $company = DB::table('cleaning_v3_supervisor_cash_accounts')
            ->whereNotNull('received_by')->whereColumn('received_by', '!=', 'collector_user_id')
            ->whereNotNull('receipt_reference')->whereNotNull('receipt_evidence')
            ->whereDate('received_at', $date)->sum('company_amount');
        return ['treasuryCustomerCashSyp' => bcadd((string) $treasury, '0', 2),
            'supervisorCompanyReceiptsSyp' => bcadd((string) $company, '0', 2)];
    }

    public function completedExecutionSessionsForDay(CarbonInterface|string|null $day = null): int
    {
        $date = $this->dateString($day);

        return CleaningBookingSession::query()
            ->where('status', CleaningBookingSessionStatus::Completed->value)
            ->where(fn (Builder $query): Builder => $this->completedSessionOnDate($query, $date))
            ->count()
            + CleaningBooking::query()
                ->whereDoesntHave('sessions')
                ->where('status', CleaningBookingStatus::Completed->value)
                ->whereDate('work_finished_at', $date)
                ->count();
    }

    public function adminRevenueForDay(CarbonInterface|string|null $day = null): float
    {
        $date = $this->dateString($day);

        $sessionRevenue = (float) CleaningBookingSession::query()
            ->where('status', CleaningBookingSessionStatus::Completed->value)
            ->where(fn (Builder $query): Builder => $this->completedSessionOnDate($query, $date))
            ->sum('admin_margin_amount');

        $legacyRevenue = (float) CleaningBooking::query()
            ->whereDoesntHave('sessions')
            ->where('status', CleaningBookingStatus::Completed->value)
            ->whereDate('work_finished_at', $date)
            ->sum('admin_margin_amount');

        return round($sessionRevenue + $legacyRevenue, 2);
    }

    private function completedSessionOnDate(Builder $query, string $date): Builder
    {
        return $query
            ->whereDate('customer_completed_at', $date)
            ->orWhere(function (Builder $fallback) use ($date): void {
                $fallback
                    ->whereNull('customer_completed_at')
                    ->whereDate('work_finished_at', $date);
            });
    }

    private function dateString(CarbonInterface|string|null $day): string
    {
        if ($day instanceof CarbonInterface) {
            return CarbonImmutable::instance($day)->toDateString();
        }

        if (is_string($day) && mb_trim($day) !== '') {
            return CarbonImmutable::parse($day, config('app.timezone'))->toDateString();
        }

        return CarbonImmutable::now(config('app.timezone'))->toDateString();
    }
}
