<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use InvalidArgumentException;
use Modules\Cleaning\Models\CleaningMaterial;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningMaterialTypeQuantityRule;

final class CleaningMaterialQuoteService
{
    /**
     * @param  array<string, mixed>  $propertyDetails
     * @return array{lines:array<int, array<string, mixed>>,total:float}
     */
    public function quote(array $propertyDetails, ?array $selectedTypeIds = null, bool $enforceStock = true, bool $roundPackages = true): array
    {
        $roomBreakdown = is_array($propertyDetails['room_size_breakdown'] ?? null)
            ? $propertyDetails['room_size_breakdown']
            : [];
        $cleaningMode = (string) ($propertyDetails['cleaning_mode'] ?? 'regular');
        $lines = [];

        $materialTypes = CleaningMaterialType::query()
            ->where('is_active', true)
            ->whereHas('unit', fn ($query) => $query->where('is_active', true))
            ->with([
                'unit',
                'materials' => fn ($query) => $query
                    ->where('is_active', true)
                    ->with(['quantityRules' => fn ($rules) => $rules->where('is_active', true)])
                    ->orderBy('id'),
                'quantityRules' => fn ($query) => $query
                    ->where('is_active', true)
                    ->where('requires_admin_resolution', false),
            ])
            ->get();

        foreach ($materialTypes as $materialType) {
            if ($selectedTypeIds !== null && ! in_array((int) $materialType->id, $selectedTypeIds, true)) {
                continue;
            }
            if ($materialType->unit === null) {
                continue;
            }

            $quantity = $this->quantityForType($materialType, $roomBreakdown, $cleaningMode);
            // Whole inventory packages and pieces are never billed as fractions.
            if ($roundPackages && in_array(mb_strtolower((string) $materialType->unit->code), ['pack', 'package', 'bottle', 'piece'], true)) {
                $quantity = (float) ceil($quantity);
            }
            if ($quantity <= 0) {
                continue;
            }

            $available = round((float) $materialType->materials->sum('stock_quantity'), 3);
            if ($enforceStock && $available < $quantity) {
                throw new InvalidArgumentException("Insufficient stock for {$materialType->name}.");
            }

            $unitPrice = max(0.0, (float) $materialType->price_per_unit);
            $lines[] = [
                // Kept as a read-only legacy hint. Reservation always allocates
                // across products from the material type under a database lock.
                'materialId' => (int) ($materialType->materials->first()?->id ?? 0),
                'materialTypeId' => (int) $materialType->id,
                'unitId' => (int) $materialType->unit->id,
                'name' => $materialType->name,
                'categoryKey' => $materialType->category_key ?? 'other',
                'quantity' => $quantity,
                'unit' => $materialType->unit->code,
                'unitLabel' => $materialType->unit->name,
                'unitPrice' => $unitPrice,
                'totalPrice' => round($quantity * $unitPrice, 2),
            ];
        }

        return [
            'lines' => $lines,
            'total' => round(array_sum(array_column($lines, 'totalPrice')), 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $roomBreakdown
     */
    private function quantityForType(CleaningMaterialType $materialType, array $roomBreakdown, string $cleaningMode): float
    {
        $quantity = 0.0;

        foreach ($roomBreakdown as $roomType => $sizeCounts) {
            if (! is_array($sizeCounts)) {
                continue;
            }

            foreach ($sizeCounts as $roomSize => $count) {
                $roomCount = max(0, (int) $count);
                if ($roomCount === 0) {
                    continue;
                }

                $rule = $this->bestRule($materialType, (string) $roomType, (string) $roomSize, $cleaningMode);
                if (! $rule instanceof CleaningMaterialTypeQuantityRule) {
                    continue;
                }

                $quantity += $roomCount * max(0.0, (float) $rule->quantity_per_room);
            }
        }

        return round($quantity, 3);
    }

    private function bestRule(
        CleaningMaterialType $materialType,
        string $roomType,
        string $roomSize,
        string $cleaningMode,
    ): ?CleaningMaterialTypeQuantityRule {
        $typeRule = $this->selectRule($materialType->quantityRules, $roomType, $roomSize, $cleaningMode);

        if ($typeRule instanceof CleaningMaterialTypeQuantityRule) {
            return $typeRule;
        }

        // Compatibility for v2 records written against the original product-
        // scoped rules. New rules are type-scoped, but an unambiguous legacy
        // match remains readable until administrators complete the backfill.
        $legacyRule = $this->selectRule(
            $materialType->materials->flatMap(static fn (CleaningMaterial $material) => $material->quantityRules),
            $roomType, $roomSize, $cleaningMode,
        );

        if ($legacyRule === null) {
            return null;
        }

        return new CleaningMaterialTypeQuantityRule([
            'room_type' => $legacyRule->room_type,
            'room_size' => $legacyRule->room_size,
            'cleaning_mode' => $legacyRule->cleaning_mode,
            'quantity_per_room' => $legacyRule->quantity_per_room,
            'is_active' => true,
            'requires_admin_resolution' => false,
        ]);
    }

    /** Exact published rule evaluation, with the same precedence as the existing estimator. */
    public function snapshotQuantity(iterable $rules, array $roomBreakdown, string $mode, string $unitCode, string $additional = '0.00000'): string
    {
        return $this->snapshotQuantityForModes($rules, [$mode => $roomBreakdown], $unitCode, $additional);
    }

    /** Aggregate every room before rounding, including across cleaning modes. */
    public function snapshotQuantityForModes(iterable $rules, array $roomsByMode, string $unitCode, string $additional = '0.00000', ?string $percentage = null): string
    {
        $quantity = bcadd($additional, '0', 5);
        foreach ($roomsByMode as $mode => $roomBreakdown) {
            if (! in_array($mode, ['regular', 'deep'], true)) {
                throw new InvalidArgumentException('Invalid material cleaning mode.');
            }
            foreach ($roomBreakdown as $roomType => $sizes) {
                foreach ($sizes as $size => $count) {
                    $rule = $this->selectRule($rules, $roomType, $size, $mode);
                    if ($rule !== null) {
                        $quantity = bcadd($quantity, bcmul((string) $rule->quantity_per_room, (string) $count, 5), 5);
                    }
                }
            }
        }
        if ($percentage !== null) {
            $quantity = bcmul($quantity, bcdiv(bcadd('100', $percentage, 2), '100', 4), 9);
        }
        $precision = $percentage === null ? 5 : 9;
        if (in_array(mb_strtolower($unitCode), ['pack', 'package', 'bottle', 'piece'], true)
            && bccomp($quantity, bcdiv($quantity, '1', 0), $precision) > 0) {
            return bcadd(bcdiv($quantity, '1', 0), '1', 3);
        }

        $rounded = bcdiv($quantity, '1', 3);
        return bccomp($quantity, $rounded, $precision) > 0 ? bcadd($rounded, '0.001', 3) : $rounded;
    }

    /** Equal-priority conflicts must not depend on insertion order or a stock SKU. */
    private function selectRule(iterable $rules, string $roomType, string $roomSize, string $mode): ?object
    {
        $matching = collect($rules)->filter(static fn ($rule): bool =>
            ($rule->room_type === null || $rule->room_type === $roomType)
            && ($rule->room_size === null || $rule->room_size === $roomSize)
            && ($rule->cleaning_mode === null || $rule->cleaning_mode === $mode)
        )->sortByDesc(CleaningMaterialTypeQuantityRule::specificity(...));
        $best = $matching->first();
        if ($best !== null && $matching->contains(static fn ($rule): bool =>
            CleaningMaterialTypeQuantityRule::specificity($rule) === CleaningMaterialTypeQuantityRule::specificity($best)
            && abs((float) $rule->quantity_per_room - (float) $best->quantity_per_room) > 0.000000001
        )) {
            throw new InvalidArgumentException('Ambiguous cleaning material quantity rules require administrator review.');
        }

        return $best;
    }
}
