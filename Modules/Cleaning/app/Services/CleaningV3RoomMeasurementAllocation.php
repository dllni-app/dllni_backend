<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

/** Adapter for the existing per-size counts: each measured room is charged once. */
final class CleaningV3RoomMeasurementAllocation
{
    public function __construct(
        private readonly CleaningRoomModeAllocation $legacy,
        private readonly CleaningV3RoomMeasurementDraft $measurements,
    ) {}

    /**
     * The existing answer counts are validated against the independent room
     * instances. Only server-derived tariff groups reach the evaluator.
     */
    public function normalize(CleaningV3CatalogVersion $catalog, array $fields, array $answers, mixed $input, mixed $propertyKey): array
    {
        $property = $catalog->items->firstWhere('item_key', $propertyKey);
        $pricing = $property?->source_type === 'property' ? ($property->input_rules['propertyAreaPricing'] ?? null) : null;
        $selected = array_filter($fields, static fn ($field) => $field['sourceType'] === 'room' && array_key_exists($field['key'], $answers));
        $measured = array_filter($selected, static fn ($field) => isset($field['roomAreaBoundsSqm']));
        if ($input === null && $measured === []) {
            return ['counts' => null, 'instances' => [], 'propertyPricing' => $pricing];
        }
        if (! is_array($input)) {
            throw new DomainException('V3_ROOM_MEASUREMENT_REQUIRED');
        }

        $legacyInput = $input;
        $byLine = [];
        $byItem = [];
        $seen = [];
        foreach ($selected as $field) {
            $key = $field['key'];
            $row = $input[$key] ?? null;
            if (! is_array($row)) {
                throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
            }
            $raw = $row['instances'] ?? null;
            unset($legacyInput[$key]['instances']);
            if (! isset($field['roomAreaBoundsSqm'])) {
                if (array_key_exists('instances', $row)) {
                    throw new DomainException('V3_ROOM_MEASUREMENT_NOT_SUPPORTED');
                }
                continue;
            }
            if (! is_array($pricing) || ! is_array($raw)) {
                throw new DomainException('V3_ROOM_MEASUREMENT_REQUIRED');
            }

            $component = $field['roomAreaComponentKey'];
            $normalized = $this->measurements->normalize($raw, [
                $component => [
                    'bounds' => $field['roomAreaBoundsSqm'],
                    'scopesByMode' => [
                        'regular' => in_array('regular', $field['wholePreviewModes'], true) ? ['whole'] : [],
                        'deep' => array_values(array_unique([...array_column($field['deepScopeChoices'], 'key'),
                            ...(in_array('deep', $field['wholePreviewModes'], true) ? ['whole'] : [])])),
                    ],
                ],
            ], array_keys($pricing['dirt']));
            if (count($normalized) !== $answers[$key]) {
                throw new DomainException('V3_ROOM_MEASUREMENT_COUNT_MISMATCH');
            }

            $derived = ['regular' => 0, 'deep' => 0];
            $deepScopes = [];
            foreach ($normalized as $room) {
                $id = $room['roomInstanceId'];
                if (isset($seen[$id])) {
                    throw new DomainException('V3_ROOM_INSTANCE_INVALID');
                }
                $seen[$id] = true;
                if (count($seen) > 40) {
                    throw new DomainException('V3_ROOM_MEASUREMENT_LIST_INVALID');
                }
                if (($room['measurementMode'] === 'preset' && $room['sizeKey'] !== $field['roomSizeKey'])
                    || ($room['measurementMode'] === 'oversize' && $field['roomSizeKey'] !== 'large')) {
                    throw new DomainException('V3_ROOM_MEASUREMENT_SIZE_MISMATCH');
                }
                if ($room['measurementMode'] === 'oversize' && $room['scopeKeys'] !== ['whole']) {
                    // Additional area rates for partial deep scopes require
                    // separate commercial approval; do not charge a whole room.
                    throw new DomainException('V3_ROOM_AREA_PARTIAL_SCOPE_REVIEW_REQUIRED');
                }
                $mode = $room['cleaningMode'];
                $derived[$mode]++;
                if ($mode === 'deep') {
                    $deepScopes[] = $room['scopeKeys'];
                }
                foreach ($room['scopeKeys'] as $scope) {
                    $byLine[$key.'|'.$mode.'|'.$scope][] = $room;
                }
            }
            if ($deepScopes !== [] && array_filter($deepScopes, static fn ($scopes) => $scopes !== ['whole']) !== []) {
                $derived['deepScopes'] = $deepScopes;
            }
            // Preserve compatibility with old request shape, while rejecting
            // contradictory aggregate and per-room representations.
            $expected = $this->legacy->normalize([$field], [$key => $answers[$key]], [$key => $derived]);
            $provided = $this->legacy->normalize([$field], [$key => $answers[$key]], [$key => $legacyInput[$key]]);
            if ($expected !== $provided) {
                throw new DomainException('V3_ROOM_MEASUREMENT_COUNT_MISMATCH');
            }
            $byItem[$key] = $normalized;
        }
        $counts = $this->legacy->normalize($fields, $answers, $legacyInput);
        foreach ($byLine as &$rooms) {
            usort($rooms, static fn ($a, $b) => strcmp($a['roomInstanceId'], $b['roomInstanceId']));
        }
        unset($rooms);
        foreach ($byItem as &$rooms) {
            usort($rooms, static fn ($a, $b) => strcmp($a['roomInstanceId'], $b['roomInstanceId']));
        }
        unset($rooms);

        return ['counts' => $counts, 'instances' => $byLine, 'byItem' => $byItem, 'propertyPricing' => $pricing];
    }
}
