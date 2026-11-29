<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;

/**
 * Read-only reconciliation warning for V2 bookings.
 *
 * Does not authorize charging a customer or treating an unexplained deficit
 * as an approved platform subsidy. Never updates amounts or assignments.
 */
final class CleaningBookingFinancialExposureService
{
    /**
     * Current persisted assignment amounts, not a statement of final settlement.
     * V3 non-event bookings must resolve one exact daily execution; event bookings
     * retain the existing display-execution convention. No legacy parent fallback.
     *
     * @return array{executionId:int,total:?string,assignments:array}|null
     */
    public function v3AssignmentAmounts(CleaningBooking $booking): ?array
    {
        if ($booking->contract_version !== 'v3') {
            return null;
        }

        $session = $booking->isEventAssistanceBooking()
            ? app(CleaningBookingTeamPresentation::class)->displaySession($booking)
            : app(CleaningV3DailyBookingProjection::class)->execution($booking);
        if ($session === null) {
            return null;
        }

        $assignments = $session->workerAssignments()->whereNull('released_at')
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->with('worker.user')->get();
        $total = $assignments->isEmpty() ? null : '0.00';
        $rows = [];
        foreach ($assignments as $assignment) {
            $raw = (string) $assignment->getRawOriginal('worker_amount');
            $amount = $assignment->currency === 'SYP'
                && preg_match('/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D', $raw)
                ? bcadd($raw, '0', 2) : null;
            $total = $total === null || $amount === null ? null : bcadd($total, $amount, 2);
            $rows[] = [
                'assignmentId' => (int) $assignment->id,
                'worker' => $assignment->worker?->user?->name ?? $assignment->worker?->first_name,
                'status' => $assignment->status->value,
                'amount' => $amount,
            ];
        }

        return ['executionId' => (int) $session->id, 'total' => $total, 'assignments' => $rows];
    }

    /**
     * @return array{customerTotal:float,workerPayable:float,adminMargin:float,supervisorFee:float,supervisorCompensation:float,gap:float,source:string}|null
     */
    public function forBooking(CleaningBooking $booking): ?array
    {
        if (! is_array(data_get($booking->property_details, '_time_period_v2'))) {
            return null;
        }

        $accepted = CleaningBookingWorkerAssignmentStatus::acceptedValues();
        $parents = $booking->workerAssignments()->whereIn('status', $accepted);
        $parentCount = (clone $parents)->count();

        if ($parentCount > 0) {
            $payable = (float) $parents->sum('worker_amount') - (float) $parents->sum('admin_margin_amount');
            $source = 'booking_assignments';
        } else {
            // Some V2 bookings have only session assignments. Never add both
            // sources, because their amounts can represent the same work.
            $payable = (float) $booking->sessions()
                ->join('cleaning_booking_session_worker_assignments as swa', 'swa.cleaning_booking_session_id', '=', 'cleaning_booking_sessions.id')
                ->whereIn('swa.status', $accepted)
                ->sum('swa.worker_amount');
            $payable -= (float) $booking->sessions()
                ->join('cleaning_booking_session_worker_assignments as swa', 'swa.cleaning_booking_session_id', '=', 'cleaning_booking_sessions.id')
                ->whereIn('swa.status', $accepted)
                ->sum('swa.admin_margin_amount');
            $source = 'session_assignments';
        }

        $customerTotal = round(max(0.0, (float) $booking->total_price), 2);
        $workerPayable = round(max(0.0, $payable), 2);
        $adminMargin = round(max(0.0, (float) $booking->admin_margin_amount), 2);
        // The customer quotation earmarks this fee for supervising the team.
        // It is NOT an employee payout confirmation or an extra charge. A
        // legacy V2 booking may have allocated the entire service price to
        // workers despite retaining this quoted supervisor fee in its JSON.
        // Reconcile the money reserved for all obligations without changing
        // a historical bill or retroactively reducing accepted worker offers.
        $supervisorFee = round(max(0.0, (float) data_get(
            $booking->property_details,
            '_supervisor_pricing.fee',
            0,
        )), 2);
        $supervisorCompensation = round(max(0.0, (float) data_get(
            $booking->property_details,
            '_supervisor_pricing.compensationAmount',
            0,
        )), 2);

        return [
            'customerTotal' => $customerTotal,
            'workerPayable' => $workerPayable,
            'adminMargin' => $adminMargin,
            'supervisorFee' => $supervisorFee,
            'supervisorCompensation' => $supervisorCompensation,
            'gap' => round(max(0.0, $workerPayable + $adminMargin + $supervisorCompensation - $customerTotal), 2),
            'source' => $source,
        ];
    }
}
