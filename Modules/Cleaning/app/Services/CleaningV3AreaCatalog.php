<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningDirtinessLevel;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

/** Copies administrative definitions into the immutable catalog review boundary. */
final class CleaningV3AreaCatalog
{
    public function __construct(private readonly CleaningV3RoomAreaCalculator $calculator) {}

    public function syncDraft(CleaningV3CatalogVersion $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $version = CleaningV3CatalogVersion::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $version->assertEditable();
            $items = $version->items()->lockForUpdate()->get();
            foreach ($items as $item) {
                $rules = $item->input_rules ?? [];
                unset($rules['roomAreaBounds'], $rules['roomAreaRates'], $rules['propertyAreaPricing']);
                if ($item->is_enabled && $item->source_type === 'room') {
                    $room = CleaningRoomType::query()->whereKey($item->source_id)->lockForUpdate()->firstOrFail();
                    $raw = $room->area_measurement_draft;
                    if (! is_array($raw)) {
                        throw new DomainException('V3_ROOM_AREA_BOUNDS_INVALID:'.$item->item_key);
                    }
                    $rules['roomAreaBounds'] = $this->calculator->normalizeBounds(array_map(static fn ($value) => is_float($value) ? (string) $value : $value, $raw));
                    if (($rules['materialRoomSize'] ?? null) === 'large') {
                        $rules['roomAreaRates'] = $this->rates($raw);
                    }
                }
                if ($item->is_enabled && $item->source_type === 'property') {
                    $property = CleaningHomeType::query()->whereKey($item->source_id)->lockForUpdate()->firstOrFail();
                    $rules['propertyAreaPricing'] = $this->property($property->area_pricing_draft);
                }
                if ($rules !== ($item->input_rules ?? [])) {
                    $item->update(['input_rules' => $rules]);
                }
            }
            $issues = $this->issues($version->fresh());
            if ($issues !== []) {
                throw new DomainException(implode(' | ', $issues));
            }
        });
    }

    /** Existing catalogs are unchanged until the explicit draft import action. */
    public function issues(CleaningV3CatalogVersion $version): array
    {
        $version->loadMissing('items');
        $enabled = $version->items->where('is_enabled', true);
        if (! $enabled->contains(fn ($item) => isset($item->input_rules['roomAreaBounds']) || isset($item->input_rules['propertyAreaPricing']))) {
            return [];
        }
        $issues = [];
        $components = [];
        $properties = 0;
        foreach ($enabled as $item) {
            $rules = $item->input_rules ?? [];
            try {
                if ($item->source_type === 'property') {
                    $properties++;
                    $this->property($rules['propertyAreaPricing'] ?? null, true);
                } elseif ($item->source_type === 'room') {
                    $bounds = $this->calculator->normalizeBounds(is_array($rules['roomAreaBounds'] ?? null) ? $rules['roomAreaBounds'] : []);
                    $size = $rules['materialRoomSize'] ?? '';
                    if ($item->measurement_mode !== 'count' || ! isset($bounds[$size])) {
                        throw new DomainException('V3_ROOM_AREA_SIZE_MAPPING_INVALID');
                    }
                    $source = (int) $item->source_id;
                    if (isset($components[$source]['bounds']) && $components[$source]['bounds'] !== $bounds
                        || isset($components[$source]['sizes'][$size])) {
                        throw new DomainException('V3_ROOM_AREA_COMPONENT_CONFLICT');
                    }
                    $components[$source]['bounds'] = $bounds;
                    $components[$source]['sizes'][$size] = true;
                    if ($size === 'large') {
                        $this->rates($rules['roomAreaRates'] ?? []);
                    }
                } elseif (isset($rules['roomAreaBounds']) || isset($rules['roomAreaRates']) || isset($rules['propertyAreaPricing'])) {
                    throw new DomainException('V3_ROOM_AREA_SOURCE_INVALID');
                }
            } catch (DomainException $error) {
                $issues[] = $error->getMessage().':'.$item->item_key;
            }
        }
        if ($properties === 0 || $components === []) {
            $issues[] = 'V3_ROOM_AREA_PROPERTY_REQUIRED';
        }
        foreach ($components as $source => $component) {
            if (count($component['sizes']) !== 3) {
                $issues[] = 'V3_ROOM_AREA_SIZE_MAPPING_INCOMPLETE:'.$source;
            }
        }
        return $issues;
    }

    private function decimal(mixed $raw, bool $signed = false): string
    {
        if ((! is_string($raw) && ! is_int($raw) && ! is_float($raw)) || preg_match($signed
            ? '/^-?(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D'
            : '/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D', (string) $raw) !== 1) {
            throw new DomainException('V3_ROOM_AREA_CONFIGURATION_INVALID');
        }
        if ($signed && bccomp((string) $raw, '-100', 2) < 0) {
            throw new DomainException('V3_ROOM_RESOURCE_PERCENTAGE_INVALID');
        }
        return bcadd((string) $raw, '0', 2);
    }

    private function rates(mixed $raw): array
    {
        $result = [];
        foreach (['regular', 'deep'] as $mode) {
            $result[$mode] = [
                'extraPrice' => $this->decimal($raw[$mode]['extraPrice'] ?? null),
                'extraMinutes' => $this->decimal($raw[$mode]['extraMinutes'] ?? null),
            ];
        }
        return $result;
    }

    private function property(mixed $raw, bool $snapshot = false): array
    {
        if (! is_array($raw)) {
            throw new DomainException('V3_ROOM_AREA_PROPERTY_CONFIGURATION_INVALID');
        }
        $dirt = [];
        if ($snapshot) {
            foreach ($raw['dirt'] ?? [] as $key => $value) {
                if (! is_string($key) || $key === '') {
                    throw new DomainException('V3_ROOM_DIRT_LEVEL_INVALID');
                }
                $dirt[$key] = $this->decimal($value);
            }
            if ($dirt === []) {
                throw new DomainException('V3_ROOM_DIRT_LEVEL_INVALID');
            }
        } else {
            $levels = CleaningDirtinessLevel::query()->where('is_active', true)->pluck('slug')->all();
            foreach ($raw['dirt'] ?? [] as $row) {
                $key = $row['level'] ?? null;
                if (! is_string($key) || ! in_array($key, $levels, true) || isset($dirt[$key])) {
                    throw new DomainException('V3_ROOM_DIRT_LEVEL_INVALID');
                }
                $dirt[$key] = $this->decimal($row['percentage'] ?? null);
            }
            if ($levels === [] || array_diff($levels, array_keys($dirt)) !== []) {
                throw new DomainException('V3_ROOM_DIRT_LEVEL_INVALID');
            }
        }
        ksort($dirt, SORT_STRING);
        return [
            'general' => $this->decimal($raw['general'] ?? null),
            'regular' => ($raw['regular'] ?? null) === null || $raw['regular'] === '' ? null : $this->decimal($raw['regular']),
            'deep' => ($raw['deep'] ?? null) === null || $raw['deep'] === '' ? null : $this->decimal($raw['deep']),
            'materials' => $this->decimal($raw['materials'] ?? null, true),
            'equipment' => $this->decimal($raw['equipment'] ?? null, true),
            'dirt' => $dirt,
        ];
    }
}
