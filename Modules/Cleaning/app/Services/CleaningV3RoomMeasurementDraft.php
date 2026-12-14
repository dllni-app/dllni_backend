<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;

/**
 * Normalize the measured-room portion of a booking draft. The permitted
 * components, boundaries, scopes and dirt levels are server-owned inputs.
 * No client-supplied pricing or scheduling values are accepted.
 */
final class CleaningV3RoomMeasurementDraft
{
    public function __construct(private readonly CleaningV3RoomAreaCalculator $calculator = new CleaningV3RoomAreaCalculator) {}

    /**
     * @param array<string,array{bounds:array,scopesByMode:array}> $components
     * @param list<string> $dirtLevels
     * @return list<array<string,mixed>>
     */
    public function normalize(mixed $rooms, array $components, array $dirtLevels): array
    {
        if (! is_array($rooms) || ! array_is_list($rooms) || count($rooms) < 1 || count($rooms) > 40) {
            throw new DomainException('V3_ROOM_MEASUREMENT_LIST_INVALID');
        }
        $seen = [];
        $result = [];
        foreach ($rooms as $index => $room) {
            $path = 'rooms.'.$index;
            if (! is_array($room) || array_is_list($room) || array_diff(array_keys($room), [
                'roomInstanceId', 'componentKey', 'measurementMode', 'sizeKey',
                'actualAreaSqm', 'cleaningMode', 'dirtLevelKey', 'scopeKeys',
            ]) !== []) {
                throw new DomainException('V3_ROOM_FIELDS_INVALID:'.$path);
            }
            $id = $room['roomInstanceId'] ?? null;
            if (! is_string($id) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,79}$/D', $id) !== 1 || isset($seen[$id])) {
                throw new DomainException('V3_ROOM_INSTANCE_INVALID:'.$path.'.roomInstanceId');
            }
            $seen[$id] = true;
            $component = $room['componentKey'] ?? null;
            if (! is_string($component) || ! isset($components[$component])) {
                throw new DomainException('V3_ROOM_COMPONENT_INVALID:'.$path.'.componentKey');
            }
            $spec = $components[$component];
            $bounds = $this->calculator->normalizeBounds($spec['bounds']);
            $mode = $room['cleaningMode'] ?? null;
            if (! in_array($mode, ['regular', 'deep'], true)) {
                throw new DomainException('V3_ROOM_MODE_INVALID:'.$path.'.cleaningMode');
            }
            $dirt = $room['dirtLevelKey'] ?? null;
            if (! is_string($dirt) || ! in_array($dirt, $dirtLevels, true)) {
                throw new DomainException('V3_ROOM_DIRT_LEVEL_INVALID:'.$path.'.dirtLevelKey');
            }
            $scopes = $room['scopeKeys'] ?? ['whole'];
            $allowed = $spec['scopesByMode'][$mode] ?? [];
            if (! is_array($scopes) || ! array_is_list($scopes) || $scopes === [] || count($scopes) > 30) {
                throw new DomainException('V3_ROOM_SCOPES_INVALID:'.$path.'.scopeKeys');
            }
            foreach ($scopes as $scope) {
                if (! is_string($scope) || ! in_array($scope, $allowed, true)) {
                    throw new DomainException('V3_ROOM_SCOPES_INVALID:'.$path.'.scopeKeys');
                }
            }
            if (count(array_unique($scopes)) !== count($scopes)
                || (in_array('whole', $scopes, true) && count($scopes) !== 1)
                || ($mode === 'regular' && $scopes !== ['whole'])) {
                throw new DomainException('V3_ROOM_SCOPES_INVALID:'.$path.'.scopeKeys');
            }
            sort($scopes, SORT_STRING);

            $measurement = $room['measurementMode'] ?? null;
            $size = $room['sizeKey'] ?? null;
            $area = $room['actualAreaSqm'] ?? null;
            if ($measurement === 'preset') {
                if (! is_string($size) || ! isset($bounds[$size]) || array_key_exists('actualAreaSqm', $room)) {
                    throw new DomainException('V3_ROOM_MEASUREMENT_INVALID:'.$path.'.sizeKey');
                }
                $measurementFields = ['sizeKey' => $size];
            } elseif ($measurement === 'oversize') {
                if (! is_string($area) || array_key_exists('sizeKey', $room)) {
                    throw new DomainException('V3_ROOM_MEASUREMENT_INVALID:'.$path.'.actualAreaSqm');
                }
                try {
                    $normalizedArea = $this->calculator->normalizeArea($area);
                    if ($this->calculator->classifyArea($bounds, $normalizedArea) !== 'oversize') {
                        throw new DomainException('V3_ROOM_AREA_MUST_EXCEED_LARGE');
                    }
                } catch (DomainException $error) {
                    throw new DomainException($error->getMessage().':'.$path.'.actualAreaSqm', 0, $error);
                }
                $measurementFields = ['actualAreaSqm' => $normalizedArea];
            } else {
                throw new DomainException('V3_ROOM_MEASUREMENT_INVALID:'.$path.'.measurementMode');
            }
            $result[] = [
                'roomInstanceId' => $id,
                'componentKey' => $component,
                'measurementMode' => $measurement,
                ...$measurementFields,
                'cleaningMode' => $mode,
                'dirtLevelKey' => $dirt,
                'scopeKeys' => $scopes,
            ];
        }

        return $result;
    }
}
