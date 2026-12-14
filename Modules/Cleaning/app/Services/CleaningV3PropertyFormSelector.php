<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

/** Explicit property membership is opt-in per catalog; legacy flat catalogs stay compatible. */
final class CleaningV3PropertyFormSelector
{
    public function validKeys(mixed $keys): bool
    {
        if (! is_array($keys) || ! array_is_list($keys) || $keys === [] || count($keys) > 100) {
            return false;
        }
        foreach ($keys as $key) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $key) !== 1) {
                return false;
            }
        }

        return count(array_unique($keys)) === count($keys);
    }

    /** @param list<array<string,mixed>> $fields */
    public function issues(array $fields): array
    {
        $properties = array_column(array_filter($fields, static fn ($field) => $field['sourceType'] === 'property'), 'key');
        $issues = [];
        foreach ($fields as $field) {
            if (! ($field['propertyScopeConfigured'] ?? false)) {
                continue;
            }
            if ($field['sourceType'] === 'property' || ! $this->validKeys($field['propertyKeys'] ?? null)
                || array_diff($field['propertyKeys'], $properties) !== []) {
                $issues[] = 'INVALID_PROPERTY_MEMBERSHIP:'.$field['key'];
            }
        }

        return $issues;
    }

    /** @param list<array<string,mixed>> $fields */
    public function select(array $fields, mixed $propertyKey): array
    {
        // Standalone hourly work has no property/task form. It is selected
        // exclusively by a validated timed schedule, never a raw answer.
        $fields = array_values(array_filter($fields, static fn ($field) => $field['sourceType'] !== 'hourly_worker'));
        $grouped = array_filter($fields, static fn ($field) => ($field['propertyScopeConfigured'] ?? false) || isset($field['roomDirtLevelKeys'])) !== [];
        if (! $grouped) {
            if ($propertyKey !== null) {
                throw new CleaningV3VisitPlanException('propertyKey', 'V3_PROPERTY_NOT_SUPPORTED');
            }

            return $fields;
        }
        if ($this->issues($fields) !== []) {
            throw new CleaningV3VisitPlanException('catalog', 'V3_PROPERTY_CONFIGURATION_INVALID');
        }
        $properties = array_column(array_filter($fields, static fn ($field) => $field['sourceType'] === 'property'), 'key');
        if (! is_string($propertyKey) || ! in_array($propertyKey, $properties, true)) {
            throw new CleaningV3VisitPlanException('propertyKey', 'V3_PROPERTY_REQUIRED');
        }

        return array_values(array_filter($fields, static fn ($field) =>
            $field['sourceType'] === 'property'
                ? $field['key'] === $propertyKey
                : (! ($field['propertyScopeConfigured'] ?? false) || in_array($propertyKey, $field['propertyKeys'], true))
        ));
    }

    public function forDraft(array $fields, mixed $propertyKey, mixed $timedRule): array
    {
        if (is_array($timedRule) && is_string($timedRule['eventItemKey'] ?? null)) {
            $hourly = array_values(array_filter($fields, static fn ($field) =>
                $field['key'] === $timedRule['eventItemKey'] && $field['sourceType'] === 'hourly_worker'));
            if ($hourly !== []) {
                if ($propertyKey !== null || ($timedRule['propertyKey'] ?? null) !== null
                    || count($hourly) !== 1 || ! $hourly[0]['supportedByServer'] || $hourly[0]['required']
                    || $hourly[0]['propertyScopeConfigured']) {
                    throw new CleaningV3VisitPlanException('eventRule', 'V3_HOURLY_SCHEDULE_INVALID');
                }
                return $hourly;
            }

            // Standalone occasion bookings use the selected event tariff and
            // have no property answers. Older property-scoped drafts still
            // pass through the normal membership checks below.
            if ($propertyKey === null && ($timedRule['propertyKey'] ?? null) === null) {
                $events = array_values(array_filter($fields, static fn ($field) =>
                    $field['key'] === $timedRule['eventItemKey'] && $field['sourceType'] === 'event_type'));
                if (count($events) === 1 && $events[0]['supportedByServer'] && ! $events[0]['required']) {
                    return $events;
                }
            }
        }
        return $this->select($fields, $propertyKey);
    }
}
