<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\CleaningEquipmentReservation;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** One physical receipt for the exact signed visit and all of its required supplies. */
final class CleaningV3SuppliesReceiptService
{
    public function capabilities(CleaningBooking $booking, User $actor): array
    {
        $empty = ['receiptVisitId' => null, 'receiptReservationIds' => [], 'canReceiveSupplies' => false];
        if ($booking->contract_version !== 'v3' || $booking->payment_change_hold_id !== null) {
            return $empty;
        }
        $visits = $booking->sessions()->whereNotIn('status', ['completed', 'cancelled', 'skipped', 'superseded'])->get();
        // Independent daily bookings have one visit. Do not silently merge
        // different visit/custodian scopes into a booking-wide receipt.
        if ($visits->count() !== 1) {
            return $empty;
        }
        $visit = $visits->first();
        if (! $this->authorized($booking, $visit, $actor)
            || ! app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $visit)) {
            return $empty;
        }
        $rows = $this->reservations($booking, $visit)->get();
        $status = app(CleaningV3MaterialPreparation::class)->displayStatus($booking);
        $eligible = $this->eligible($booking, $visit, $actor, $rows, $status);
        return [
            'receiptVisitId' => (int) $visit->id,
            'receiptReservationIds' => $rows->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'canReceiveSupplies' => $eligible && ($status === 'ready' || $rows->contains('status', 'handed_over')),
        ];
    }

    public function receive(int $bookingId, int $visitId, array $reservationIds, User $actor, bool $supervisor): void
    {
        DB::transaction(function () use ($bookingId, $visitId, $reservationIds, $actor, $supervisor): void {
            $booking = CleaningBooking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            abort_unless($booking->contract_version === 'v3', 404);
            $visit = $booking->sessions()->whereKey($visitId)->lockForUpdate()->firstOrFail();
            abort_unless(app(CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($booking) === $supervisor
                && $this->authorized($booking, $visit, $actor), 404, 'Booking inventory not found.');
            if ($supervisor) {
                app(SupervisedTeamService::class)->assertSupervisor($actor);
            }
            $activeVisits = $booking->sessions()->whereNotIn('status', ['completed', 'cancelled', 'skipped', 'superseded'])->count();
            if ($activeVisits !== 1 || $visit->isTerminal() || $booking->payment_change_hold_id !== null
                || ! app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $visit)) {
                throw new ConflictHttpException('V3_SUPPLIES_RECEIPT_UNAVAILABLE');
            }
            app(CleaningCustomerPayment::class)->assertCollected($booking);
            $status = app(CleaningV3MaterialPreparation::class)->displayStatus($booking);
            if ($status === 'ready') {
                // Revalidate signed quantities, movement evidence and revision.
                if (! in_array(app(CleaningV3MaterialPreparation::class)->allocate($booking), ['allocated', 'already_allocated'], true)) {
                    throw new ConflictHttpException('V3_SUPPLIES_RECEIPT_STALE');
                }
            }
            $booking->unsetRelation('materialKit');
            $rows = $this->reservations($booking, $visit)->lockForUpdate()->get();
            $expected = $rows->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $submitted = array_map('intval', $reservationIds);
            sort($submitted);
            if ($submitted !== $expected || ! $this->eligible($booking, $visit, $actor, $rows, $status)
                || ($status === 'not_required' && $rows->isEmpty())) {
                throw new ConflictHttpException('V3_SUPPLIES_RECEIPT_STALE');
            }
            $group = app(CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($booking);
            if ($status === 'ready') {
                if ($group) {
                    app(CleaningMaterialInventoryService::class)->receiveKitForSupervisor($booking, $actor, null, 'Confirmed physical supplies receipt');
                } else {
                    app(CleaningOperationalExtrasService::class)->receiveMaterialKit($booking, $actor->worker);
                }
            }
            foreach ($rows->where('status', 'handed_over') as $reservation) {
                if ($group) {
                    app(CleaningEquipmentHandoverService::class)->acknowledgeBySupervisor($reservation, $actor);
                } else {
                    app(CleaningOperationalExtrasService::class)->acknowledgeEquipment($reservation, $actor->worker);
                }
            }
        }, 3);
    }

    private function authorized(CleaningBooking $booking, CleaningBookingSession $visit, User $actor): bool
    {
        if (! $actor->is_active) {
            return false;
        }
        $policy = app(CleaningGroupCustodyPolicy::class);
        if ($policy->usesSupervisorCustody($booking)) {
            return app(CleaningSupervisorAssignmentService::class)->activeSupervisorId($booking) === (int) $actor->id;
        }
        return $actor->worker instanceof Worker
            && $policy->individualWorkerId($booking, $visit) === (int) $actor->worker->id;
    }

    private function reservations(CleaningBooking $booking, CleaningBookingSession $visit)
    {
        return CleaningEquipmentReservation::query()->where('cleaning_booking_id', $booking->id)
            ->where('cleaning_booking_session_id', $visit->id)->whereNull('payment_quote_id')
            ->where('status', '!=', 'released')->with('equipment')->orderBy('id');
    }

    private function eligible(CleaningBooking $booking, CleaningBookingSession $visit, User $actor, $rows, string $status): bool
    {
        if (! in_array($status, ['not_required', 'ready', 'received'], true)) {
            return false;
        }
        $group = app(CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($booking);
        $kit = $booking->materialKit;
        if ($status === 'received' && ($kit?->received_at === null || ($group
            ? ((int) $kit->received_by_supervisor_user_id !== (int) $actor->id || $kit->received_by_worker_id !== null)
            : ((int) $kit->received_by_worker_id !== (int) $actor->worker?->id || $kit->received_by_supervisor_user_id !== null)))) {
            return false;
        }
        $expected = array_sum(array_map(fn ($request) => (int) ($request['quantity'] ?? 0), $visit->pricing_snapshot['equipmentRequests'] ?? []));
        return $rows->count() === $expected && $rows->every(fn ($row): bool =>
            in_array($row->status, ['handed_over', 'acknowledged'], true) && $row->handed_over_at !== null
            && ($row->status !== 'acknowledged' || $row->acknowledged_at !== null)
            && $row->equipment?->is_active && $row->equipment?->status === 'in_use'
            && ($group
                ? ((int) $row->supervisor_user_id === (int) $actor->id && $row->worker_id === null)
                : ((int) $row->worker_id === (int) $actor->worker?->id && $row->supervisor_user_id === null)));
    }
}
