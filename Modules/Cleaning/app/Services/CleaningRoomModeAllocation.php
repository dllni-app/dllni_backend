<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;

/** Validated per-room-type/size allocation; every selected unit must be accounted for. */
final class CleaningRoomModeAllocation
{
    public function normalize(array $fields, array $answers, mixed $input): array
    {
        if (! is_array($input) || $input === [] || array_is_list($input) || count($input) > 100) {
            throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
        }
        $result = [];
        foreach ($fields as $field) {
            $key = $field['key'];
            if ($field['sourceType'] !== 'room' || ! array_key_exists($key, $answers)) {
                continue;
            }
            if ($field['measurementMode'] !== 'count' || $field['componentId'] !== 'stepper'
                || ! is_int($answers[$key]) || $answers[$key] < 1 || $answers[$key] > 40) {
                throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
            }
            $row = $input[$key] ?? null;
            if (! is_array($row) || array_diff(array_keys($row), ['regular', 'deep', 'deepScopes']) !== []
                || ! is_int($row['regular'] ?? null) || ! is_int($row['deep'] ?? null)
                || $row['regular'] < 0 || $row['deep'] < 0
                || $row['regular'] > 40 || $row['deep'] > 40
                || $row['regular'] + $row['deep'] !== $answers[$key]) {
                throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
            }
            if ($row['regular'] > 0 && ! in_array('regular', $field['wholePreviewModes'], true)) {
                throw new DomainException('ROOM_MODE_TARIFF_UNAVAILABLE');
            }
            $normalized = ['regular' => $row['regular'], 'deep' => $row['deep']];
            if (array_key_exists('deepScopes', $row)) {
                // Each entry belongs to one deep-cleaned room of this exact type/size.
                // Whole-room and component pricing are mutually exclusive for that unit.
                $choices = array_column($field['deepScopeChoices'] ?? [], 'key');
                $units = $row['deepScopes'];
                if ($row['deep'] === 0 || ! is_array($units) || ! array_is_list($units)
                    || count($units) !== $row['deep']) {
                    throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
                }
                foreach ($units as &$scopes) {
                    if (! is_array($scopes) || ! array_is_list($scopes) || $scopes === [] || count($scopes) > 30) {
                        throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
                    }
                    foreach ($scopes as $scope) {
                        if (! is_string($scope) || ! in_array($scope, $choices, true)) {
                            throw new DomainException('ROOM_MODE_TARIFF_UNAVAILABLE');
                        }
                    }
                    if (count(array_unique($scopes)) !== count($scopes)
                        || (in_array('whole', $scopes, true) && count($scopes) !== 1)) {
                        throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
                    }
                    sort($scopes, SORT_STRING);
                }
                unset($scopes);
                usort($units, static fn (array $a, array $b): int => strcmp(implode('|', $a), implode('|', $b)));
                // Preserve the original whole-room contract and fingerprints.
                if (array_filter($units, static fn (array $scopes): bool => $scopes !== ['whole']) !== []) {
                    $normalized['deepScopes'] = $units;
                }
            } elseif ($row['deep'] > 0 && ! in_array('deep', $field['wholePreviewModes'], true)) {
                throw new DomainException('ROOM_MODE_TARIFF_UNAVAILABLE');
            }
            $result[$key] = $normalized;
        }
        if ($result === [] || array_diff_key($input, $result) !== []) {
            throw new DomainException('INVALID_ROOM_MODE_ALLOCATION');
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    public function selectedMode(array $allocation): string
    {
        $regular = array_sum(array_column($allocation, 'regular'));
        $deep = array_sum(array_column($allocation, 'deep'));

        return $regular > 0 && $deep > 0 ? 'mixed' : ($deep > 0 ? 'deep' : 'regular');
    }
}
