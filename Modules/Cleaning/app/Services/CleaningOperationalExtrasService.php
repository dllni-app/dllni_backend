<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;
use Modules\Cleaning\Models\CleaningBookingSpecialService;
use Modules\Cleaning\Models\CleaningEquipmentReservation;

final class CleaningOperationalExtrasService
{
    public function __construct(
        private readonly CleaningSpecialistEquipmentReservationService $equipmentReservations,
    ) {}

    public function receiveMaterialKit(CleaningBooking $booking, Worker $worker): CleaningBookingMaterialKit
    {
        return DB::transaction(function () use ($booking, $worker): CleaningBookingMaterialKit {
            $booking = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if (app(CleaningGroupCustodyPolicy::class)->usesSupervisorMaterialCustody($booking)) {
                throw ValidationException::withMessages(['kit' => 'A supervised-team material kit must be received by its assigned supervisor.']);
            }
            $this->assertAssigned($booking, $worker);
            if ($booking->contract_version === 'v3') {
                app(CleaningCustomerPayment::class)->assertCollected($booking);
                $visits = $booking->sessions()->whereNotIn('status', ['completed', 'cancelled', 'skipped', 'superseded'])->lockForUpdate()->get();
                abort_unless($visits->count() === 1
                    && app(CleaningGroupCustodyPolicy::class)->individualWorkerId($booking, $visits->first()) === (int) $worker->id
                    && app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $visits->first()), 403);
            }
            $kit = CleaningBookingMaterialKit::query()
                ->where('cleaning_booking_id', $booking->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($kit->status === CleaningBookingMaterialKit::RECEIVED) {
                abort_unless((int) $kit->received_by_worker_id === (int) $worker->id
                    && $kit->received_by_supervisor_user_id === null, 403, 'Material kit is held by another custodian.');
                return $kit;
            }
            if (in_array($booking->status->value, ['cancelled', 'completed', 'partially_completed'], true)) {
                throw ValidationException::withMessages(['kit' => 'The booking is no longer active.']);
            }
            if ($kit->status !== CleaningBookingMaterialKit::READY) {
                throw ValidationException::withMessages(['kit' => ['The material kit is not ready for handover.']]);
            }
            $kit->forceFill([
                'status' => CleaningBookingMaterialKit::RECEIVED,
                'received_by_worker_id' => $worker->id,
                'received_at' => now(),
            ])->save();

            return $kit->fresh() ?? $kit;
        }, 3);
    }

    public function startSpecialService(CleaningBookingSpecialService $line, Worker $worker): CleaningBookingSpecialService
    {
        return DB::transaction(function () use ($line, $worker): CleaningBookingSpecialService {
            $locked = CleaningBookingSpecialService::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $booking = CleaningBooking::query()->findOrFail($locked->cleaning_booking_id);
            $this->assertV2SpecialServiceExecutionAvailable($booking);
            $this->assertAssigned($booking, $worker);
            $this->equipmentReservations->assertReservedForExecution($locked, $worker);

            if ($locked->assigned_worker_id !== null && (int) $locked->assigned_worker_id !== (int) $worker->id) {
                abort(403, 'This special service is assigned to another worker.');
            }
            if ($locked->execution_status === 'in_progress') {
                return $locked->fresh(['items', 'equipmentReservations.equipment']) ?? $locked;
            }
            if (in_array($locked->execution_status, ['completed', 'unable'], true)) {
                throw ValidationException::withMessages(['service' => ['This special service is already terminal.']]);
            }

            $locked->forceFill([
                'assigned_worker_id' => $worker->id,
                'execution_status' => 'in_progress',
                'started_at' => $locked->started_at ?? now(),
            ])->save();

            return $locked->fresh(['items', 'equipmentReservations.equipment']) ?? $locked;
        }, 3);
    }

    public function finishSpecialService(
        CleaningBookingSpecialService $line,
        Worker $worker,
        string $status,
        ?string $reason,
        array $afterImages,
    ): CleaningBookingSpecialService {
        return DB::transaction(function () use ($line, $worker, $status, $reason, $afterImages): CleaningBookingSpecialService {
            $locked = CleaningBookingSpecialService::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $booking = CleaningBooking::query()->findOrFail($locked->cleaning_booking_id);
            $this->assertV2SpecialServiceExecutionAvailable($booking);
            $this->assertAssigned($booking, $worker);
            if ((int) $locked->assigned_worker_id !== (int) $worker->id) {
                abort(403, 'This special service is assigned to another worker.');
            }
            $status = $status === 'completed' ? 'completed' : 'unable';
            if (in_array($locked->execution_status, ['completed', 'unable'], true)) {
                if ($locked->execution_status === $status) {
                    return $locked->fresh(['items', 'equipmentReservations.equipment']) ?? $locked;
                }

                throw ValidationException::withMessages(['service' => ['This special service already has a different terminal status.']]);
            }
            if ($locked->execution_status !== 'in_progress') {
                throw ValidationException::withMessages(['service' => ['Start the special service before finishing it.']]);
            }
            if ($status === 'unable' && ! filled($reason)) {
                throw ValidationException::withMessages(['reason' => ['A reason is required when a service cannot be completed.']]);
            }
            $locked->forceFill([
                'execution_status' => $status,
                'unable_reason' => $status === 'unable' ? mb_substr((string) $reason, 0, 2000) : null,
                'completed_at' => now(),
            ])->save();

            if ($afterImages !== []) {
                $first = $locked->items()->orderBy('id')->first();
                $first?->forceFill(['after_images' => array_values($afterImages)])->save();
            }

            return $locked->fresh(['items', 'equipmentReservations.equipment']) ?? $locked;
        });
    }

    public function acknowledgeEquipment(CleaningEquipmentReservation $reservation, Worker $worker): CleaningEquipmentReservation
    {
        return DB::transaction(function () use ($reservation, $worker): CleaningEquipmentReservation {
            $this->assertV3WorkerEquipmentCustody($reservation, $worker, false);
            $locked = CleaningEquipmentReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->worker_id === (int) $worker->id, 403, 'Equipment is assigned to another worker.');
            if ($locked->status === 'acknowledged') {
                return $locked->fresh() ?? $locked;
            }
            if ($locked->status !== 'handed_over' || $locked->handed_over_at === null) {
                throw ValidationException::withMessages(['equipment' => ['Administrator must hand over equipment before worker acknowledgement.']]);
            }
            $locked->forceFill(['status' => 'acknowledged', 'acknowledged_at' => $locked->acknowledged_at ?? now()])->save();
            $this->auditEquipmentWorkerAction($locked, $worker, 'equipment_acknowledged', 'handed_over', 'acknowledged');

            return $locked->fresh() ?? $locked;
        });
    }

    public function returnEquipment(CleaningEquipmentReservation $reservation, Worker $worker, ?string $failureReason): CleaningEquipmentReservation
    {
        return DB::transaction(function () use ($reservation, $worker, $failureReason): CleaningEquipmentReservation {
            $this->assertV3WorkerEquipmentCustody($reservation, $worker, true);
            $locked = CleaningEquipmentReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->worker_id === (int) $worker->id, 403, 'Equipment is assigned to another worker.');
            $failed = filled($failureReason);
            $targetStatus = $failed ? 'failure_pending_confirmation' : 'return_pending_confirmation';
            if (in_array($locked->status, ['return_pending_confirmation', 'failure_pending_confirmation'], true)) {
                if ($locked->status === $targetStatus) {
                    return $locked->fresh() ?? $locked;
                }
                throw ValidationException::withMessages(['equipment' => ['A different return report is already pending administrator confirmation.']]);
            }
            if ($locked->status !== 'acknowledged') {
                throw ValidationException::withMessages(['equipment' => ['Worker must acknowledge the handed-over asset before returning it.']]);
            }
            $locked->forceFill([
                'status' => $targetStatus,
                'returned_at' => now(),
                'failure_reason' => $failed ? mb_substr((string) $failureReason, 0, 2000) : null,
            ])->save();
            $this->auditEquipmentWorkerAction(
                $locked, $worker, 'equipment_return_reported', 'acknowledged', $targetStatus,
                $failed ? (string) $failureReason : 'Worker reported equipment returned'
            );

            return $locked->fresh() ?? $locked;
        });
    }

    private function assertV3WorkerEquipmentCustody(CleaningEquipmentReservation $reservation, Worker $worker, bool $returning): void
    {
        if ($reservation->cleaning_booking_id === null) {
            return;
        }
        $booking = CleaningBooking::query()->whereKey($reservation->cleaning_booking_id)->lockForUpdate()->firstOrFail();
        if ($booking->contract_version !== 'v3') {
            return;
        }
        $visit = $booking->sessions()->whereKey($reservation->cleaning_booking_session_id)->lockForUpdate()->firstOrFail();
        $policy = app(CleaningGroupCustodyPolicy::class);
        abort_if($policy->usesSupervisorCustody($booking) || $reservation->payment_quote_id !== null
            || $reservation->supervisor_user_id !== null, 403);
        if (! $returning) {
            abort_unless(! $visit->isTerminal() && $policy->individualWorkerId($booking, $visit) === (int) $worker->id
                && app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $visit), 403);
            app(CleaningCustomerPayment::class)->assertCollected($booking);
        }
    }

    private function auditEquipmentWorkerAction(
        CleaningEquipmentReservation $reservation,
        Worker $worker,
        string $action,
        string $before,
        string $after,
        ?string $reason = null,
    ): void {
        DB::table('cleaning_operational_action_audits')->insert([
            'action' => $action,
            'cleaning_booking_id' => $reservation->cleaning_booking_id ?? $reservation->bookingSpecialService?->cleaning_booking_id,
            'cleaning_booking_session_id' => $reservation->cleaning_booking_session_id,
            'cleaning_equipment_reservation_id' => $reservation->id,
            'actor_user_id' => $worker->user_id,
            'reason' => $reason,
            'before_snapshot' => json_encode(['status' => $before], JSON_THROW_ON_ERROR),
            'after_snapshot' => json_encode(['status' => $after], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertAssigned(CleaningBooking $booking, Worker $worker): void
    {
        $direct = (int) ($booking->worker_id ?? 0) === (int) $worker->id;
        $assigned = $booking->workerAssignments()
            ->where('worker_id', $worker->id)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues())
            ->exists();
        $sessionAssigned = $booking->sessions()->whereHas('workerAssignments', fn ($query) => $query
            ->where('worker_id', $worker->id)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues()))->exists();
        abort_unless($direct || $assigned || $sessionAssigned, 403, 'Booking is not assigned to this worker.');
    }

    private function assertV2SpecialServiceExecutionAvailable(CleaningBooking $booking): void
    {
        if (! $booking->isV2OperationalGroup()) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'code' => 'CLEANING_V2_VISIT_EXECUTION_UNAVAILABLE',
            'message' => 'تنفيذ خدمات زيارة مجموعة التنظيف غير متاح حتى اعتماد مسار التنفيذ على مستوى الزيارة.',
        ], 422));
    }
}
