<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use App\Models\User;
use App\Models\Worker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingMaterial;
use Modules\Cleaning\Models\CleaningEquipmentReservation;
use Modules\Cleaning\Services\CleaningEquipmentHandoverService;
use Modules\Cleaning\Services\CleaningGroupCustodyPolicy;
use Modules\Cleaning\Services\CleaningMaterialInventoryService;
use Modules\Cleaning\Services\CleaningV3MaterialPreparation;
use Modules\Cleaning\Services\CleaningV3SuppliesReceiptService;
use Modules\Cleaning\Services\SupervisedTeamService;

final class CleaningInventoryCustodyController
{
    public function __construct(private readonly SupervisedTeamService $teams) {}

    public function showWorker(Request $request, int $booking): JsonResponse
    {
        $worker = $request->user()?->worker;
        abort_unless($worker instanceof Worker, 403, 'Worker account required.');
        $row = CleaningBooking::query()->findOrFail($booking);
        $assigned = $row->contract_version === 'v3'
            ? $row->sessions()->where('status', '!=', 'superseded')
                ->whereHas('workerAssignments', fn ($query) => $query->where('worker_id', $worker->id)
                    ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())->whereNull('released_at'))->exists()
            : ((int) $row->worker_id === (int) $worker->id || $row->workerAssignments()
                ->where('worker_id', $worker->id)
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())->exists());
        abort_unless($assigned, 404, 'Booking not found.');

        // Materials for a supervised group are issued to its supervisor. Workers
        // see only individually assigned reusable assets in that case.
        return response()->json(['data' => $this->inventory($row, $worker, app(CleaningGroupCustodyPolicy::class)->usesSupervisorMaterialCustody($row), actor: $request->user())]);
    }

    public function showSupervisor(Request $request, int $booking): JsonResponse
    {
        $row = $this->assignedSupervisorBooking($request, $booking);

        return response()->json(['data' => $this->inventory($row, actor: $this->user($request))]);
    }

    public function receiveWorkerSupplies(Request $request, int $booking, CleaningV3SuppliesReceiptService $receipt): JsonResponse
    {
        $worker = $request->user()?->worker;
        abort_unless($worker instanceof Worker, 403, 'Worker account required.');
        $row = CleaningBooking::query()->findOrFail($booking);
        abort_if(app(CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($row), 404);
        $data = $request->validate(['visitId' => ['required', 'integer', 'min:1'], 'reservationIds' => ['present', 'array'], 'reservationIds.*' => ['integer', 'min:1', 'distinct']]);
        $receipt->receive($booking, $data['visitId'], $data['reservationIds'], $request->user(), false);
        return $this->showWorker($request, $booking);
    }

    public function receiveSupervisorSupplies(Request $request, int $booking, CleaningV3SuppliesReceiptService $receipt): JsonResponse
    {
        $this->assignedSupervisorBooking($request, $booking);
        $data = $request->validate(['visitId' => ['required', 'integer', 'min:1'], 'reservationIds' => ['present', 'array'], 'reservationIds.*' => ['integer', 'min:1', 'distinct']]);
        $receipt->receive($booking, $data['visitId'], $data['reservationIds'], $this->user($request), true);
        return $this->showSupervisor($request, $booking);
    }

    public function receiveSupervisorKit(Request $request, int $booking, CleaningMaterialInventoryService $materials): JsonResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $supervisor = $this->user($request);
        $row = $this->assignedSupervisorBooking($request, $booking);
        abort_if($row->contract_version === 'v3', 409, 'V3_USE_SUPPLIES_RECEIPT');
        $kit = $materials->receiveKitForSupervisor($row, $supervisor, null, (string) ($validated['note'] ?? 'Supervisor acknowledged material kit receipt'));

        return response()->json(['data' => ['materialKit' => [
            'id' => $kit->id, 'status' => $kit->status,
            'receivedBySupervisorUserId' => $kit->received_by_supervisor_user_id,
            'receivedAt' => $kit->received_at?->toIso8601String(),
        ]]]);
    }

    public function acknowledgeSupervisorEquipment(Request $request, int $reservation, CleaningEquipmentHandoverService $handover): JsonResponse
    {
        $record = CleaningEquipmentReservation::query()->findOrFail($reservation);
        $supervisor = $this->user($request);
        $booking = $this->reservationBooking($record);
        app(CleaningGroupCustodyPolicy::class)->assertActiveSupervisor($booking, $supervisor);
        abort_if($booking->contract_version === 'v3', 409, 'V3_USE_SUPPLIES_RECEIPT');
        $result = $handover->acknowledgeBySupervisor($record, $supervisor);

        return response()->json(['data' => ['reservation' => $this->equipmentRow($result)]]);
    }

    public function returnSupervisorEquipment(Request $request, int $reservation, CleaningEquipmentHandoverService $handover): JsonResponse
    {
        $validated = $request->validate(['failureReason' => ['nullable', 'string', 'max:2000']]);
        $record = CleaningEquipmentReservation::query()->findOrFail($reservation);
        $supervisor = $this->user($request);
        $result = $handover->reportReturnBySupervisor($record, $supervisor, $validated['failureReason'] ?? null);

        return response()->json(['data' => ['reservation' => $this->equipmentRow($result)]]);
    }

    private function inventory(CleaningBooking $booking, ?Worker $worker = null, bool $hideGroupMaterials = false, bool $showMaterialPrices = false, ?User $actor = null): array
    {
        $booking->loadMissing(['materialKit', 'materials.material.materialType.unit', 'materials.materialType', 'materials.unit']);
        if ($booking->contract_version === 'v3' && $booking->materialKit?->status === 'received') {
            $hideGroupMaterials = $hideGroupMaterials || ($worker !== null
                ? (int) $booking->materialKit->received_by_worker_id !== (int) $worker->id
                : (int) $booking->materialKit->received_by_supervisor_user_id !== (int) $actor?->id);
        }
        $kit = $hideGroupMaterials ? null : $booking->materialKit;
        $materials = $hideGroupMaterials ? [] : $booking->materials->where('inventory_status', '!=', 'released')->values()->map(fn (CleaningBookingMaterial $line): array => [
            'id' => $line->id,
            'materialId' => $line->cleaning_material_id,
            'name' => $line->material?->name,
            'type' => $line->materialType?->name ?? $line->material?->materialType?->name,
            'unit' => $line->unit?->symbol ?? $line->material?->materialType?->unit?->symbol,
            'issuedQuantity' => (float) $line->quantity,
            'usedQuantity' => $line->used_quantity === null ? null : (float) $line->used_quantity,
            'returnedQuantity' => $line->returned_quantity === null ? null : (float) $line->returned_quantity,
            'damagedQuantity' => $line->damaged_quantity === null ? null : (float) $line->damaged_quantity,
            'lostQuantity' => $line->lost_quantity === null ? null : (float) $line->lost_quantity,
            'status' => $line->inventory_status,
            ...($showMaterialPrices ? [
                'unitPrice' => round((float) $line->unit_price, 2),
                'totalPrice' => round((float) $line->total_price, 2),
            ] : []),
        ])->all();

        $equipment = CleaningEquipmentReservation::query()->with('equipment')
            ->where(function ($query) use ($booking): void {
                $query->where('cleaning_booking_id', $booking->id)
                    ->orWhereHas('bookingSpecialService', fn ($special) => $special->where('cleaning_booking_id', $booking->id));
            })
            ->whereNull('payment_quote_id')
            ->when($worker, function ($query) use ($booking, $worker, $hideGroupMaterials): void {
                if ($booking->contract_version !== 'v3') {
                    $query->where('worker_id', $worker->id);
                } elseif ($hideGroupMaterials) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->where(fn ($scope) => $scope->where('worker_id', $worker->id)
                        ->orWhere(fn ($unissued) => $unissued->where('status', 'reserved')->whereNull('worker_id')
                            ->whereNull('supervisor_user_id')->whereHas('session.workerAssignments', fn ($assignment) =>
                                $assignment->where('worker_id', $worker->id)->whereNull('released_at')
                                    ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues()))));
                }
            })
            ->when($booking->contract_version === 'v3' && $worker === null && $actor !== null, fn ($query) => $query
                ->where(fn ($scope) => $scope->where('supervisor_user_id', $actor->id)
                    ->orWhere(fn ($unissued) => $unissued->where('status', 'reserved')->whereNull('supervisor_user_id')->whereNull('worker_id'))))
            ->orderBy('id')->get()
            ->map(fn (CleaningEquipmentReservation $reservation): array => $this->equipmentRow($reservation))->all();

        return [
            'bookingId' => $booking->id,
            'contractVersion' => $booking->contract_version,
            ...($actor === null || ($booking->contract_version === 'v3' && $hideGroupMaterials)
                ? ['receiptVisitId' => null, 'receiptReservationIds' => [], 'canReceiveSupplies' => false]
                : app(CleaningV3SuppliesReceiptService::class)->capabilities($booking, $actor)),
            'materialStatus' => app(CleaningV3MaterialPreparation::class)->displayStatus($booking),
            'materialCustodian' => app(CleaningGroupCustodyPolicy::class)->usesSupervisorMaterialCustody($booking) ? 'supervisor' : 'worker',
            'materialKit' => $kit ? [
                'id' => $kit->id, 'status' => $kit->status,
                'receivedByWorkerId' => $kit->received_by_worker_id,
                'receivedBySupervisorUserId' => $kit->received_by_supervisor_user_id,
                'receivedAt' => $kit->received_at?->toIso8601String(),
            ] : null,
            'materials' => $materials,
            ...($showMaterialPrices ? [
                'materialsTotal' => round((float) $booking->materials->sum('total_price'), 2),
            ] : []),
            'equipment' => $equipment,
        ];
    }

    private function equipmentRow(CleaningEquipmentReservation $reservation): array
    {
        $reservation->loadMissing('equipment');

        return [
            'reservationId' => $reservation->id,
            'equipmentId' => $reservation->cleaning_special_service_equipment_id,
            'assetCode' => $reservation->equipment?->asset_code,
            'name' => $reservation->equipment?->name,
            'status' => $reservation->status,
            'custodianType' => $reservation->supervisor_user_id === null ? 'worker' : 'supervisor',
            'workerId' => $reservation->worker_id,
            'supervisorUserId' => $reservation->supervisor_user_id,
            'reservedUntil' => $reservation->reserved_until?->toIso8601String(),
            'handedOverAt' => $reservation->handed_over_at?->toIso8601String(),
            'acknowledgedAt' => $reservation->acknowledged_at?->toIso8601String(),
            'returnedAt' => $reservation->returned_at?->toIso8601String(),
            'returnConfirmedAt' => $reservation->return_confirmed_at?->toIso8601String(),
            'returnResolution' => $reservation->return_resolution,
            'failureReason' => $reservation->failure_reason,
        ];
    }

    private function user(Request $request): User
    {
        return $this->teams->assertSupervisor($request->user());
    }

    private function assignedSupervisorBooking(Request $request, int $bookingId): CleaningBooking
    {
        $booking = CleaningBooking::query()->findOrFail($bookingId);
        $supervisor = $this->user($request);
        app(CleaningGroupCustodyPolicy::class)->assertActiveSupervisor($booking, $supervisor, materialCustody: true);

        return $booking;
    }

    private function reservationBooking(CleaningEquipmentReservation $reservation): CleaningBooking
    {
        if ($reservation->cleaning_booking_id !== null) {
            return CleaningBooking::query()->findOrFail($reservation->cleaning_booking_id);
        }

        $bookingId = $reservation->bookingSpecialService?->cleaning_booking_id;
        abort_unless($bookingId !== null, 404, 'Booking inventory not found.');

        return CleaningBooking::query()->findOrFail($bookingId);
    }
}
