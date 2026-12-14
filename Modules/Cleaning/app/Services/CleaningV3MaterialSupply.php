<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningMaterialTypeQuantityRule;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningV3CatalogItem;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

/** Cost-only consumables use the existing type rules, frozen in the published item. */
final class CleaningV3MaterialSupply
{
    public const CHOICES = ['customer_all', 'platform_all', 'platform_missing'];

    public function isCostOnly(CleaningV3CatalogItem $item): bool
    {
        return $item->source_type === 'material' && array_key_exists('materialSupply', $item->input_rules ?? []);
    }

    /** Build a deterministic draft snapshot; never called to price a published catalog. */
    public function snapshot(int $typeId): array
    {
        $type = CleaningMaterialType::query()->with(['unit', 'quantityRules'])->find($typeId);
        $price = $type?->catalogUnitPrice();
        if ($price === null) {
            throw new DomainException('MATERIAL_TYPE_PRICE_UNAVAILABLE');
        }
        $rules = [];
        $active = $type->quantityRules->where('is_active', true);
        foreach ($active as $rule) {
            $quantity = (float) $rule->quantity_per_room;
            if ($rule->requires_admin_resolution || ! is_finite($quantity) || $quantity <= 0
                || abs($quantity - round($quantity, 3)) > 0.000000001
                || ! in_array($rule->room_size, [null, 'small', 'medium', 'large', 'very_large'], true)
                || ! in_array($rule->cleaning_mode, [null, 'regular', 'deep'], true)) {
                throw new DomainException('MATERIAL_TYPE_RULES_INVALID');
            }
            foreach ($rules as $other) {
                if (CleaningMaterialTypeQuantityRule::specificity($rule) === CleaningMaterialTypeQuantityRule::specificity((object) $other)
                    && CleaningMaterialTypeQuantityRule::overlaps($rule, (object) $other)
                    && abs($quantity - (float) $other['quantity_per_room']) > 0.000000001) {
                    throw new DomainException('MATERIAL_TYPE_RULES_INVALID');
                }
            }
            $rules[] = [
                'room_type' => $rule->room_type, 'room_size' => $rule->room_size,
                'cleaning_mode' => $rule->cleaning_mode, 'quantity_per_room' => number_format($quantity, 3, '.', ''),
            ];
        }
        usort($rules, static fn ($a, $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return [
            'version' => 1, 'unitId' => (int) $type->unit->id,
            'unitCode' => (string) $type->unit->code, 'unitLabel' => (string) $type->unit->name,
            'unitPriceSyp' => $price, 'rules' => $rules,
        ];
    }

    public function roomMappingValid(CleaningV3CatalogItem $item): bool
    {
        $rules = $item->input_rules ?? [];
        return $item->source_type === 'room' && $item->measurement_mode === 'count'
            && in_array($rules['materialRoomSize'] ?? null, ['small', 'medium', 'large', 'very_large'], true)
            && is_string($rules['materialRoomCode'] ?? null)
            && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $rules['materialRoomCode']) === 1;
    }

    /** Explicit material quantities per priced unit of a special service. */
    public function serviceQuantities(CleaningV3CatalogItem $item): ?array
    {
        $rows = $item->input_rules['materialServiceQuantities'] ?? null;
        if ($item->source_type !== 'special_service' || ! is_array($rows) || ! array_is_list($rows) || count($rows) > 30) {
            return null;
        }
        $result = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return null;
            }
            $id = $row['materialTypeId'] ?? null;
            $quantity = $row['quantityPerUnit'] ?? null;
            if (! is_array($row) || count($row) !== 2
                || (! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
                || (int) $id < 1 || isset($result[(int) $id])
                || (! is_int($quantity) && ! is_string($quantity) && ! is_float($quantity))
                || ! preg_match('/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,3})?$/D', (string) $quantity)
                || bccomp((string) $quantity, '0', 3) <= 0) {
                return null;
            }
            $result[(int) $id] = bcadd((string) $quantity, '0', 3);
        }
        ksort($result, SORT_NUMERIC);

        return $result;
    }

    /** Return only applicable types. Unsupported room mappings never imply zero need. */
    public function options(CleaningV3CatalogVersion $catalog, array $fields, array $answers, string $mode, array $scopes, ?array $roomModeCounts = null, ?string $propertyMaterialsPct = null, bool $hasOversize = false): ?array
    {
        $items = $catalog->items->keyBy('item_key');
        $materialFields = array_values(array_filter($fields, fn ($field) => ($field['costOnlyMaterial'] ?? false) === true));
        if ($materialFields === []) {
            return null;
        }
        if ($hasOversize) {
            // Extra-area supply rates have not been commercially approved.
            // Never underquote platform-provided supplies for these rooms.
            return ['available' => false, 'items' => []];
        }
        $rooms = [];
        foreach ($fields as $field) {
            if ($field['sourceType'] !== 'room' || ! array_key_exists($field['key'], $answers)) {
                continue;
            }
            $item = $items->get($field['key']);
            $count = (string) $answers[$field['key']];
            if ($item === null || ! $this->roomMappingValid($item)
                || ! preg_match('/^[1-9][0-9]*(?:\.0{1,2})?$/D', $count)
                || ($scopes[$field['key']] ?? ['whole']) !== ['whole']
                || isset($roomModeCounts[$field['key']]['deepScopes'])) {
                return ['available' => false, 'items' => []];
            }
            $rules = $item->input_rules;
            $code = $rules['materialRoomCode'];
            $size = $rules['materialRoomSize'];
            foreach ($roomModeCounts[$field['key']] ?? [$mode => (int) $count] as $roomMode => $units) {
                if ($units > 0) {
                    $rooms[$roomMode][$code][$size] = ($rooms[$roomMode][$code][$size] ?? 0) + $units;
                }
            }
        }
        $specialQuantities = [];
        $specialSelected = false;
        $allowedTypes = array_map(fn ($field): int => (int) $items->get($field['key'])?->source_id, $materialFields);
        foreach ($fields as $field) {
            if ($field['sourceType'] !== 'special_service' || ! array_key_exists($field['key'], $answers)) {
                continue;
            }
            $count = (string) $answers[$field['key']];
            if (! is_numeric($count) || bccomp($count, '0', 3) <= 0) {
                continue;
            }
            $specialSelected = true;
            $item = $items->get($field['key']);
            $requirements = $item === null ? null : $this->serviceQuantities($item);
            if ($requirements === null || array_diff(array_keys($requirements), $allowedTypes) !== []) {
                return ['available' => false, 'items' => []];
            }
            foreach ($requirements as $typeId => $perUnit) {
                $specialQuantities[$typeId] = bcadd($specialQuantities[$typeId] ?? '0.00000',
                    bcmul($perUnit, $count, 5), 5);
            }
        }
        if ($rooms === [] && ! $specialSelected) {
            return ['available' => false, 'items' => []];
        }

        $lines = [];
        foreach ($materialFields as $field) {
            $item = $items->get($field['key']);
            $config = $item?->input_rules['materialSupply'] ?? null;
            $typeId = (int) $item?->source_id;
            if (! is_array($config) || ($config['version'] ?? null) !== 1 || isset($lines[$typeId])
                || ! is_array($config['rules'] ?? null) || ! is_int($config['unitId'] ?? null)) {
                throw new DomainException('V3_MATERIAL_CONFIGURATION_UNAVAILABLE');
            }
            try {
                $quantity = app(CleaningMaterialQuoteService::class)->snapshotQuantityForModes(
                    array_map(static fn ($rule) => (object) $rule, $config['rules']), $rooms, $config['unitCode'],
                    $specialQuantities[$typeId] ?? '0.00000', $propertyMaterialsPct,
                );
            } catch (\InvalidArgumentException) {
                throw new DomainException('V3_MATERIAL_CONFIGURATION_UNAVAILABLE');
            }
            if (bccomp($quantity, '0', 3) <= 0) {
                continue;
            }
            $price = $config['unitPriceSyp'];
            $lines[$typeId] = [
                'materialTypeId' => $typeId, 'unitId' => $config['unitId'],
                'label' => (string) $item->label_ar, 'unitCode' => $config['unitCode'],
                'unitLabel' => $config['unitLabel'], 'quantity' => $quantity,
                'unitPriceSyp' => $price, 'totalPriceSyp' => $this->amount($quantity, $price),
            ];
        }
        ksort($lines, SORT_NUMERIC);

        return ['available' => true, 'items' => array_values($lines)];
    }

    public function select(?array $options, mixed $selection): ?array
    {
        if ($options === null) {
            if ($selection !== null) {
                throw new DomainException('V3_MATERIAL_SELECTION_UNSUPPORTED');
            }
            return null;
        }
        if (! is_array($selection) || array_diff(array_keys($selection), ['choice', 'materialTypeIds']) !== []
            || ! in_array($selection['choice'] ?? null, self::CHOICES, true)
            || ! is_array($selection['materialTypeIds'] ?? null) || ! array_is_list($selection['materialTypeIds'])) {
            throw new DomainException('V3_MATERIAL_SELECTION_REQUIRED');
        }
        $choice = $selection['choice'];
        $ids = $selection['materialTypeIds'];
        if (count($ids) > 100 || collect($ids)->contains(static fn ($id) => ! is_int($id) || $id < 1)
            || count(array_unique($ids, SORT_REGULAR)) !== count($ids)
            || ($choice === 'platform_missing' ? $ids === [] : $ids !== [])) {
            throw new DomainException('V3_MATERIAL_SELECTION_INVALID');
        }
        if ($choice !== 'customer_all' && ! $options['available']) {
            throw new DomainException('V3_MATERIAL_ROOM_MAPPING_UNAVAILABLE');
        }
        if (array_diff($ids, array_column($options['items'], 'materialTypeId')) !== []) {
            throw new DomainException('V3_MATERIAL_SELECTION_INVALID');
        }
        sort($ids, SORT_NUMERIC);
        $lines = match ($choice) {
            'customer_all' => [],
            'platform_all' => $options['items'],
            'platform_missing' => array_values(array_filter($options['items'], static fn ($line) => in_array($line['materialTypeId'], $ids, true))),
        };
        if ($choice !== 'customer_all' && $lines === []) {
            throw new DomainException('V3_MATERIAL_SELECTION_INVALID');
        }
        $total = '0.00';
        foreach ($lines as $line) {
            $total = bcadd($total, $line['totalPriceSyp'], 2);
        }

        return ['version' => 1, 'choice' => $choice, 'materialTypeIds' => $ids, 'lines' => $lines, 'totalAmountSyp' => $total];
    }

    /** Verify the signed settlement extension, independently of live prices and stock. */
    public function assertSigned(array $requirements, string $expectedAmount): void
    {
        if (($requirements['version'] ?? null) !== 1
            || array_diff(array_keys($requirements), ['version', 'choice', 'materialTypeIds', 'lines', 'totalAmountSyp']) !== []
            || ! is_array($requirements['lines'] ?? null) || ! array_is_list($requirements['lines'])
            || count($requirements['lines']) > 100) {
            throw new DomainException('V3_MATERIAL_REQUIREMENTS_INVALID');
        }
        $ids = [];
        foreach ($requirements['lines'] as $line) {
            if (! is_array($line) || count($line) !== 8
                || ! is_int($line['materialTypeId'] ?? null) || $line['materialTypeId'] < 1
                || isset($ids[$line['materialTypeId']]) || ! is_int($line['unitId'] ?? null) || $line['unitId'] < 1
                || ! is_string($line['label'] ?? null) || $line['label'] === ''
                || ! is_string($line['unitCode'] ?? null) || $line['unitCode'] === ''
                || ! is_string($line['unitLabel'] ?? null) || $line['unitLabel'] === ''
                || ! is_string($line['quantity'] ?? null) || preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{3}$/D', $line['quantity']) !== 1
                || bccomp($line['quantity'], '0', 3) <= 0
                || CleaningV3CashSettlementBasis::cents($line['unitPriceSyp'] ?? null) <= 0
                || $this->amount($line['quantity'], $line['unitPriceSyp']) !== ($line['totalPriceSyp'] ?? null)) {
                throw new DomainException('V3_MATERIAL_REQUIREMENTS_INVALID');
            }
            $ids[$line['materialTypeId']] = true;
        }
        $expected = $this->select(['available' => true, 'items' => $requirements['lines']], [
            'choice' => $requirements['choice'] ?? null, 'materialTypeIds' => $requirements['materialTypeIds'] ?? null,
        ]);
        if ($requirements != $expected || $expected['totalAmountSyp'] !== $expectedAmount) {
            throw new DomainException('V3_MATERIAL_PRICE_MISMATCH');
        }
    }

    private function amount(string $quantity, string $price): string
    {
        $amount = bcdiv(bcadd(bcmul($quantity, $price, 5), '0.00500', 5), '1', 2);
        CleaningV3CashSettlementBasis::cents($amount);

        return $amount;
    }
}
