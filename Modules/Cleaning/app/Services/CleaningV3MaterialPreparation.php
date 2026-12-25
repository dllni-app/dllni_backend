<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\CleaningMaterial;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

/** Booking preparation reuses the existing material kit, inventory and custody records. */
final class CleaningV3MaterialPreparation
{
    /** @return array<int, array{materialTypeId:int,unitId:int,quantity:float,unitPrice:float,totalPrice:string}> */
    private function lines(CleaningBooking $booking): array
    {
        [$quote, $signed] = app(CleaningV3AcceptedQuoteResolver::class)->load($booking, 'V3_MATERIAL_REQUIREMENTS_UNAVAILABLE');
        $catalog = CleaningV3CatalogVersion::query()->findOrFail($booking->catalog_version_id);
        $items = $catalog->items()->where('source_type', 'material')->get()->keyBy('item_key');
        if ($items->isEmpty()) {
            return [];
        }
        $lines = [];
        foreach ($booking->sessions()->whereNotIn('status', ['superseded', 'cancelled', 'skipped'])->get() as $visit) {
            $basis = $signed['settlementBasis']['visits'][$visit->occurrence_key] ?? [];
            if (in_array($basis['billingMode'] ?? null, ['event', 'hourly'], true) && ($basis['materialAmountSyp'] ?? null) === '0.00') {
                continue; // Timed events have no room-based material requirements.
            }
            if (array_key_exists('materialRequirements', $basis)) {
                app(CleaningV3WorkRequirements::class)->assertConfirmedVisitGroups($signed, $quote->id, $visit);
                $requirements = $basis['materialRequirements'];
                app(CleaningV3MaterialSupply::class)->assertSigned($requirements, $basis['materialAmountSyp']);
                foreach ($requirements['lines'] as $entry) {
                    $typeId = $entry['materialTypeId'];
                    $type = CleaningMaterialType::query()->find($typeId);
                    if ($type === null || (int) $type->cleaning_material_unit_id !== $entry['unitId']) {
                        throw new DomainException('V3_MATERIAL_CONFIGURATION_UNAVAILABLE');
                    }
                    $line = $lines[$typeId] ?? [
                        'materialTypeId' => $typeId, 'unitId' => $entry['unitId'],
                        'quantity' => 0.0, 'unitPrice' => (float) $entry['unitPriceSyp'], 'totalPrice' => '0.00',
                    ];
                    if ($line['unitId'] !== $entry['unitId'] || $line['unitPrice'] !== (float) $entry['unitPriceSyp']) {
                        throw new DomainException('V3_MATERIAL_PRICE_MISMATCH');
                    }
                    $line['quantity'] = round($line['quantity'] + (float) $entry['quantity'], 3);
                    $line['totalPrice'] = bcadd($line['totalPrice'], $entry['totalPriceSyp'], 2);
                    $lines[$typeId] = $line;
                }
                continue;
            }
            $groups = $visit->pricing_snapshot['taskGroups'] ?? [];
            $groups = array_values(array_filter($groups, fn ($group) => $items->has($group['itemKey'])));
            // Authenticate the persisted quantities against the original signed
            // work description and the monetary sum against the signed basis.
            app(CleaningV3WorkRequirements::class)->assertConfirmedVisitGroups($signed, $quote->id, $visit);
            $total = '0.00';
            foreach ($groups as $group) {
                $typeId = (int) $items[$group['itemKey']]->source_id;
                $type = CleaningMaterialType::query()->find($typeId);
                if ($type === null || $type->cleaning_material_unit_id === null) {
                    throw new DomainException('V3_MATERIAL_CONFIGURATION_UNAVAILABLE');
                }
                $quantity = (float) $group['quantity'];
                $amount = $group['estimatedBaseAmountSyp'] ?? null;
                CleaningV3CashSettlementBasis::cents($amount);
                $line = $lines[$typeId] ?? [
                    'materialTypeId' => $typeId, 'unitId' => (int) $type->cleaning_material_unit_id,
                    'quantity' => 0.0, 'unitPrice' => 0.0, 'totalPrice' => '0.00',
                ];
                $line['quantity'] = round($line['quantity'] + $quantity, 3);
                $line['totalPrice'] = bcadd($line['totalPrice'], $amount, 2);
                $total = bcadd($total, $amount, 2);
                $lines[$typeId] = $line;
            }
            if (bccomp($total, (string) ($signed['settlementBasis']['visits'][$visit->occurrence_key]['materialAmountSyp'] ?? '-1'), 2) !== 0) {
                throw new DomainException('V3_MATERIAL_PRICE_MISMATCH');
            }
        }
        ksort($lines);
        foreach ($lines as &$line) {
            // Historical task-priced lines lack an explicit unit price. New
            // signed requirements pin it even when cent rounding changes the ratio.
            if ($line['unitPrice'] === 0.0) {
                $line['unitPrice'] = (float) bcdiv($line['totalPrice'], (string) $line['quantity'], 6);
            }
        }
        unset($line);
        return array_values($lines);
    }

    /** A read-only projection of the accepted requirements, not a stock reservation. */
    public function projection(CleaningBooking $booking): array
    {
        return DB::transaction(function () use ($booking): array {
            $booking = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $kit = $booking->materialKit()->first();
            $rows = [];
            foreach ($this->lines($booking) as $line) {
                $type = CleaningMaterialType::query()->with('unit')->findOrFail($line['materialTypeId']);
                $allocated = round((float) $booking->materials()->where('cleaning_material_type_id', $type->id)
                    ->where('cleaning_material_unit_id', $line['unitId'])->whereIn('inventory_status', ['reserved', 'consumed', 'reconciled'])->sum('quantity'), 3);
                $available = round((float) CleaningMaterial::query()->where('cleaning_material_type_id', $type->id)
                    ->where('is_active', true)->sum('stock_quantity'), 3);
                $rows[] = [
                    'name' => $type->name, 'unit' => $type->unit?->symbol ?? $type->unit?->name,
                    'required' => $line['quantity'], 'allocated' => $allocated, 'available' => $available,
                    'missing' => round(max(0, $line['quantity'] - $allocated - $available), 3),
                ];
            }

            return ['status' => $kit?->status ?? ($rows === [] ? 'not_required' : 'unavailable'), 'lines' => $rows];
        }, 3);
    }

    public function displayStatus(CleaningBooking $booking): string
    {
        if ($booking->materialKit !== null) {
            if ($booking->contract_version === 'v3' && $booking->materialKit->status === CleaningBookingMaterialKit::PREPARING) {
                return 'stock_issue';
            }
            if ($booking->contract_version === 'v3' && $booking->materialKit->status === 'released'
                && ! in_array($booking->status->value, ['cancelled', 'completed', 'partially_completed'], true)) {
                try {
                    return $this->lines($booking) === [] ? 'not_required' : 'stock_issue';
                } catch (DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                    return 'unavailable';
                }
            }
            return $booking->materialKit->status;
        }
        if ($booking->contract_version !== 'v3' || ! $booking->sessions()->whereNotIn('status', ['cancelled', 'skipped', 'superseded'])->exists()) {
            return 'unavailable';
        }
        try {
            return $this->projection($booking)['status'];
        } catch (DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return 'unavailable';
        }
    }

    /** Non-mutating preflight against the verified checkout snapshot. */
    public function assertAvailableForCheckout(array $snapshot, array $reviewedPlan, CleaningV3CatalogVersion $catalog, ?CleaningBooking $previous = null): void
    {
        $types = [];
        $materialItems = $catalog->items()->where('source_type', 'material')->get()->keyBy('item_key');
        $work = collect($reviewedPlan['capacityCheck']['visits'] ?? [])->keyBy('occurrenceKey');
        foreach ($snapshot['settlementBasis']['visits'] as $key => $basis) {
            if (isset($basis['materialRequirements'])) {
                app(CleaningV3MaterialSupply::class)->assertSigned($basis['materialRequirements'], $basis['materialAmountSyp']);
                $requirements = $basis['materialRequirements']['lines'];
            } else {
                $requirements = [];
                $total = '0.00';
                foreach ($work->get($key)['taskGroups'] ?? [] as $group) {
                    $item = $materialItems->get($group['itemKey']);
                    if ($item === null) {
                        continue;
                    }
                    $type = CleaningMaterialType::query()->findOrFail($item->source_id);
                    $requirements[] = ['materialTypeId' => (int) $type->id,
                        'unitId' => (int) $type->cleaning_material_unit_id, 'quantity' => $group['quantity']];
                    $total = bcadd($total, $group['estimatedBaseAmountSyp'], 2);
                }
                if (bccomp($total, $basis['materialAmountSyp'], 2) !== 0) {
                    throw new DomainException('V3_MATERIAL_PRICE_MISMATCH');
                }
            }
            foreach ($requirements as $line) {
                $typeId = (int) $line['materialTypeId'];
                $type = CleaningMaterialType::query()->find($typeId);
                if ($type === null || (int) $type->cleaning_material_unit_id !== (int) $line['unitId']
                    || (float) $line['quantity'] <= 0) {
                    throw new DomainException('V3_MATERIAL_CONFIGURATION_UNAVAILABLE');
                }
                $types[$typeId] = round(($types[$typeId] ?? 0) + (float) $line['quantity'], 3);
            }
        }
        ksort($types);
        foreach ($types as $typeId => $quantity) {
            $available = (float) CleaningMaterial::query()->where('cleaning_material_type_id', $typeId)
                ->where('is_active', true)->sum('stock_quantity');
            if ($previous !== null) {
                $available += (float) $previous->materials()->where('cleaning_material_type_id', $typeId)
                    ->where('inventory_status', 'reserved')->whereHas('material', fn ($query) => $query->where('is_active', true))->sum('quantity');
            }
            if (round($available, 3) < $quantity) {
                throw new DomainException('V3_MATERIAL_STOCK_SHORTAGE');
            }
        }
    }

    public function ensureKit(CleaningBooking $booking): void
    {
        if ($this->lines($booking) !== []) {
            CleaningBookingMaterialKit::query()->firstOrCreate(
                ['cleaning_booking_id' => $booking->id],
                ['status' => CleaningBookingMaterialKit::PREPARING],
            );
        } elseif ($booking->materialKit()->where('status', CleaningBookingMaterialKit::PREPARING)->exists()
            && ! $booking->materials()->exists()) {
            $booking->materialKit()->where('status', CleaningBookingMaterialKit::PREPARING)->delete();
        }
    }

    /** Allocate only after verified collection; an expected shortfall is not a failed payment. */
    public function allocate(CleaningBooking $booking): string
    {
        try {
            return $this->reservePaid($booking);
        } catch (CleaningMaterialStockShortage) {
            // The reservation savepoint has rolled back every stock movement.
            return DB::transaction(function () use ($booking): string {
                $booking = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
                if (in_array($booking->status->value, ['cancelled', 'completed', 'partially_completed'], true)) {
                    throw new DomainException('V3_MATERIAL_BOOKING_NOT_ACTIVE');
                }
                $this->assertAllocatable($booking);
                $kit = $booking->materialKit()->lockForUpdate()->first();
                if ($kit?->status === CleaningBookingMaterialKit::READY || $kit?->status === CleaningBookingMaterialKit::RECEIVED) {
                    return 'already_allocated';
                }
                $this->ensureKit($booking);
                $booking->materialKit()->where('status', 'released')->update(['status' => CleaningBookingMaterialKit::PREPARING]);
                return 'shortage';
            }, 3);
        }
    }

    /** Transitional caller: same paid allocator, never a separate preparation workflow. */
    public function prepare(CleaningBooking $booking, ?int $preparedById = null): void
    {
        if ($this->allocate($booking) === 'shortage') {
            throw new DomainException('V3_MATERIAL_STOCK_SHORTAGE');
        }
    }

    private function assertAllocatable(CleaningBooking $booking): void
    {
        if (\App\Services\Payments\OperationalCustomerPayment::isGuardedV3CashOnDelivery($booking)) {
            if (! app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking)) {
                throw new DomainException('V3_OPERATIONAL_ADMISSION_REQUIRED');
            }

            return;
        }

        app(CleaningCustomerPayment::class)->assertCollected($booking);
    }

    private function reservePaid(CleaningBooking $booking): string
    {
        return DB::transaction(function () use ($booking): string {
            $booking = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->contract_version !== 'v3' || in_array($booking->status->value, ['cancelled', 'completed', 'partially_completed'], true)) {
                throw new DomainException('V3_MATERIAL_BOOKING_NOT_ACTIVE');
            }
            $this->assertAllocatable($booking);
            $kit = $booking->materialKit()->lockForUpdate()->first();
            $required = $this->lines($booking);
            if ($required === []) {
                if ($booking->materials()->where('inventory_status', '!=', 'released')->exists() || $kit?->received_at !== null) {
                    throw new DomainException('V3_MATERIAL_RESERVATION_RECONCILIATION_REQUIRED');
                }
                return 'not_required';
            }
            if ($kit?->status === CleaningBookingMaterialKit::RECEIVED) {
                return 'already_allocated';
            }
            $kit ??= $booking->materialKit()->create(['status' => CleaningBookingMaterialKit::PREPARING]);
            $existing = $booking->materials()->where('inventory_status', 'reserved')->orderBy('id')->lockForUpdate()->get()->groupBy('cleaning_material_type_id');
            $revision = (int) ($booking->sessions()->where('status', '!=', 'superseded')->max('price_revision') ?? 1);
            if ($existing->flatten(1)->contains(fn ($row): bool => (int) $row->allocation_revision !== $revision)) {
                throw new DomainException('V3_MATERIAL_RESERVATION_RECONCILIATION_REQUIRED');
            }
            if ($booking->materials()->whereNotIn('inventory_status', ['reserved', 'released'])->exists()) {
                throw new DomainException('V3_MATERIAL_RESERVATION_RECONCILIATION_REQUIRED');
            }
            foreach ($required as $line) {
                $typeId = $line['materialTypeId'];
                $reserved = $existing->get($typeId);
                if ($reserved !== null) {
                    if (abs((float) $reserved->sum('quantity') - $line['quantity']) > 0.0001
                        || $reserved->contains(fn ($row): bool => (int) $row->cleaning_material_unit_id !== $line['unitId'])
                        || bccomp((string) $reserved->sum('total_price'), $line['totalPrice'], 2) !== 0
                        || $reserved->contains(fn ($row): bool => ! DB::table('cleaning_material_inventory_movements')
                            ->where('cleaning_booking_material_id', $row->id)
                            ->where('movement_type', 'reserved')
                            ->where('quantity_delta', -$row->quantity)->exists())) {
                        throw new DomainException('V3_MATERIAL_RESERVATION_RECONCILIATION_REQUIRED');
                    }
                    $existing->forget($typeId);
                    continue;
                }
                if ($kit->status === CleaningBookingMaterialKit::READY) {
                    throw new DomainException('V3_MATERIAL_RESERVATION_RECONCILIATION_REQUIRED');
                }
                $rows = app(CleaningMaterialInventoryService::class)->reserveTypeLine($booking, $line);
                // Preserve the signed total even where splitting stock across
                // products introduces fractional-cent rounding.
                $remaining = $line['totalPrice'];
                foreach ($rows as $index => $row) {
                    $amount = $index === count($rows) - 1 ? $remaining
                        : bcdiv(bcmul($line['totalPrice'], (string) $row->quantity, 6), (string) $line['quantity'], 2);
                    $row->forceFill(['total_price' => $amount])->save();
                    $remaining = bcsub($remaining, $amount, 2);
                }
            }
            if ($existing->isNotEmpty()) {
                throw new DomainException('V3_MATERIAL_RESERVATION_RECONCILIATION_REQUIRED');
            }
            // Readiness and the reservation commit together. Preserve the first audit stamp on retry.
            if ($kit->status !== CleaningBookingMaterialKit::READY) {
                $kit->forceFill(['status' => CleaningBookingMaterialKit::READY,
                    'prepared_at' => now(), 'prepared_by_id' => null])->save();
                return 'allocated';
            }
            return 'already_allocated';
        }, 3);
    }

    public function assertReceived(CleaningBooking $booking, CleaningBookingSession $visit): void
    {
        if ($booking->contract_version !== 'v3') {
            return;
        }
        if ($this->lines($booking) === []) {
            return;
        }
        $kit = $booking->materialKit()->lockForUpdate()->first();
        if ($kit?->status !== CleaningBookingMaterialKit::RECEIVED || $kit->received_at === null) {
            throw new DomainException('V3_MATERIAL_KIT_NOT_RECEIVED');
        }
        $policy = app(CleaningGroupCustodyPolicy::class);
        $supervised = $policy->usesSupervisorCustody($booking);
        if ($supervised
            && ((int) $kit->received_by_supervisor_user_id <= 0
                || $kit->received_by_worker_id !== null
                || (int) $kit->received_by_supervisor_user_id !== app(CleaningSupervisorAssignmentService::class)->activeSupervisorId($booking))) {
            throw new DomainException('V3_MATERIAL_KIT_NOT_RECEIVED');
        }
        if (! $supervised && ($kit->received_by_worker_id === null || $kit->received_by_supervisor_user_id !== null
            || $policy->individualWorkerId($booking, $visit) !== (int) $kit->received_by_worker_id)) {
            throw new DomainException('V3_MATERIAL_KIT_NOT_RECEIVED');
        }
    }
}
