<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Modules\Cleaning\Models\CleaningV3CatalogVersion;

/**
 * Server-catalog-only, read-only V3 capacity preview.
 *
 * Each count/piece is an independent non-splittable task. Square metres,
 * metres, hourly and fixed units are atomic lines unless a separately
 * approved decomposition rule is provided. Unsupported long jobs fail
 * closed rather than being silently split into unpriced visits.
 */
final class CleaningV3PublishedWorkloadPreviewService
{
    public function __construct(
        private readonly CleaningV3PublishedTariffEvaluator $tariffs,
        private readonly CleaningV3WorkloadCapacityPlanner $capacity,
        private readonly CleaningV3CatalogPublicSerializer $serializer,
        private readonly CleaningV3PublishedFormValidator $forms,
    ) {}

    /**
     * @param  list<array{itemKey:string,cleaningMode:string,scopeKey:string,quantity:string}>  $lines
     * @return array<string,mixed>
     */
    public function preview(
        CleaningV3CatalogVersion $catalog,
        string $publishedDigest,
        array $lines,
        int $maximumWorkers = 20,
        int $windowMinutes = 480,
    ): array {
        $prepared = $this->prepare($catalog, $publishedDigest, $lines);

        return $this->withCapacity($prepared, $maximumWorkers, $windowMinutes);
    }

    /** Build atomic tasks once from the full approved tariff tier, without requiring one visit to fit. */
    private function prepare(CleaningV3CatalogVersion $catalog, string $publishedDigest, array $lines, bool $modeAware = false): array
    {
        $priced = $this->tariffs->evaluate($catalog, $publishedDigest, $lines);
        $tasks = [];
        $items = $catalog->items->keyBy('item_key');
        foreach ($priced['lines'] as $row) {
            if (! app(CleaningV3TaskSplitPolicy::class)->valid($items->get($row['itemKey']))) {
                throw new \DomainException('V3_TASK_SPLIT_POLICY_INVALID');
            }
            $taskPrefix = $row['itemKey'].':'.$row['cleaningMode'].':'.$row['scopeKey'];
            if (strlen($taskPrefix) > 80) {
                $taskPrefix = 'task-'.hash('sha256', $taskPrefix);
            }
            $metadata = [
                'itemKey' => $row['itemKey'],
                'scopeKey' => $row['scopeKey'],
                'measurementMode' => $row['measurementMode'],
                ...($modeAware ? ['cleaningMode' => $row['cleaningMode']] : []),
            ];
            if (in_array($row['measurementMode'], ['count', 'piece'], true)) {
                $units = (int) $row['quantity'];
                if ($units > 40) {
                    throw new CleaningV3CapacityException('CAPACITY_CHECK_UNAVAILABLE', 503);
                }
                $unitMinutes = $this->roundMinutes($row['unitEffortMinutes']);
                for ($i = 1; $i <= $units; $i++) {
                    $tasks[] = [
                        'taskKey' => $taskPrefix.':'.$i,
                        'durationMinutes' => $unitMinutes,
                        'splittable' => false,
                        ...$metadata,
                        'quantity' => '1.00',
                        'amountSyp' => $row['unitPriceSyp'],
                    ];
                }
            } else {
                $quantities = app(CleaningV3TaskSplitPolicy::class)->quantities($items->get($row['itemKey']), $row['quantity']);
                $cumulativeQuantity = '0.00';
                $cumulativeAmount = '0.00';
                foreach ($quantities as $index => $quantity) {
                    $cumulativeQuantity = bcadd($cumulativeQuantity, $quantity, 2);
                    // Round cumulative money once at each boundary; the
                    // difference telescopes to the original full-tier price.
                    $nextAmount = bcdiv(bcadd(bcmul($row['unitPriceSyp'], $cumulativeQuantity, 4), '0.0050', 4), '1', 2);
                    $tasks[] = [
                        'taskKey' => $taskPrefix.':line'.($index + 1),
                        'durationMinutes' => $this->roundMinutes(bcmul($row['unitEffortMinutes'], $quantity, 4)),
                        'splittable' => false,
                        ...$metadata,
                        'quantity' => $quantity,
                        'amountSyp' => bcsub($nextAmount, $cumulativeAmount, 2),
                    ];
                    $cumulativeAmount = $nextAmount;
                }
            }

            if (count($tasks) > 40) {
                throw new CleaningV3CapacityException('CAPACITY_CHECK_UNAVAILABLE', 503);
            }
        }

        return [
            'tasks' => $tasks,
            'catalogVersionKey' => $priced['catalogVersionKey'],
            'catalogRevision' => $priced['catalogRevision'],
            'currency' => 'SYP',
            'estimatedBaseAmountSyp' => $priced['estimatedBaseAmountSyp'],
            'estimatedEffortMinutes' => $priced['estimatedEffortMinutes'],

            'requiresActualWorkerConflictCheck' => true,
            'requiresGeographicCheck' => true,
            'requiresApprovedCommercialPricing' => true,
            'canQuote' => false,
            'canBook' => false,
            'canSettle' => false,
        ];
    }

    private function withCapacity(array $prepared, int $maximumWorkers, int $windowMinutes, ?int $requestedWorkers = null): array
    {
        $tasks = array_map(static fn (array $task): array => [
            'taskKey' => $task['taskKey'], 'durationMinutes' => $task['durationMinutes'],
            'splittable' => false,
        ], $prepared['tasks']);
        unset($prepared['tasks']);
        if (array_key_exists('equipmentRequests', $prepared)) {
            $prepared['equipmentPreview'] = app(CleaningV3EquipmentPreviewService::class)->unscheduled($prepared['equipmentRequests']);
            unset($prepared['equipmentRequests']);
        }
        return [
            ...$prepared,
            ...($requestedWorkers === null ? [] : ['requestedWorkers' => $requestedWorkers]),
            'capacity' => $requestedWorkers === null
                ? $this->capacity->estimate($tasks, $maximumWorkers, $windowMinutes)
                : $this->capacityForTeam($tasks, $requestedWorkers, $windowMinutes),
        ];
    }

    /** Reuse the existing bounded task allocator to derive a feasible window
     * for the explicitly selected team, without accepting client duration.
     * Keep the last proven feasible allocation if the tighter search exhausts
     * its budget. Never return an unverified shorter duration.
     */
    private function capacityForTeam(array $tasks, int $workers, int $windowMinutes): array
    {
        $best = $this->capacity->estimate($tasks, $workers, $windowMinutes);
        $low = max(1, max(array_column($tasks, 'durationMinutes')), (int) ceil(array_sum(array_column($tasks, 'durationMinutes')) / $workers));
        $high = max(array_column($best['workerLoads'], 'effortMinutes'));

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            try {
                $candidate = $this->capacity->estimate($tasks, $workers, $middle, 10000);
                $best = $candidate;
                $high = max(array_column($candidate['workerLoads'], 'effortMinutes'));
            } catch (CleaningV3CapacityException $exception) {
                if ($exception->reasonCode === 'CAPACITY_INFEASIBLE') {
                    $low = $middle + 1;
                } elseif ($exception->reasonCode === 'CAPACITY_CHECK_UNAVAILABLE') {
                    break;
                } else {
                    throw $exception;
                }
            }
        }

        return $best;
    }

    /**
     * Price the actual validated draft, not a client-selected subset of its
     * payable fields. Numeric tariffs support whole and published deep scopes.
     * Unsupported advanced priced controls must not produce a partial total.
     */
    public function previewForm(
        CleaningV3CatalogVersion $catalog,
        string $digest,
        array $answers,
        mixed $mode,
        mixed $scopeSelections = [],
        mixed $propertyKey = null,
        int $maximumWorkers = 20,
        int $windowMinutes = 480,
        ?int $requestedWorkers = null,
        mixed $roomModeCounts = null,
    ): array {
        return $this->withCapacity(
            $this->prepareForm($catalog, $digest, $answers, $mode, $scopeSelections, $propertyKey, $roomModeCounts),
            $maximumWorkers, $windowMinutes, $requestedWorkers,
        );
    }

    /** Server-only task set, not an independently accepted price or assignment. */
    public function prepareForm(
        CleaningV3CatalogVersion $catalog,
        string $digest,
        array $answers,
        mixed $mode,
        mixed $scopeSelections = [],
        mixed $propertyKey = null,
        mixed $roomModeCounts = null,
    ): array {
        if (! in_array($mode, ['regular', 'deep'], true)) {
            throw new \DomainException('V3_CLEANING_MODE_REQUIRED');
        }
        if (! is_array($scopeSelections) || ($scopeSelections !== [] && array_is_list($scopeSelections))
            || count($scopeSelections) > 100 || ($mode !== 'deep' && $scopeSelections !== [])) {
            throw new \DomainException('INVALID_V3_SCOPE_SELECTIONS');
        }
        $fields = $this->serializer->serialize($catalog, 'ar')['items'];
        $fields = app(CleaningV3PropertyFormSelector::class)->select($fields, $propertyKey);
        foreach ($fields as $field) {
            if ($field['sourceType'] === 'event_type' && array_key_exists($field['key'], $answers)) {
                throw new \DomainException('V3_EVENT_SCHEDULE_REQUIRED');
            }
        }
        $normalized = $this->forms->normalize($fields, $answers);
        if ($roomModeCounts !== null) {
            $roomModeCounts = app(CleaningRoomModeAllocation::class)->normalize($fields, $normalized, $roomModeCounts);
            $selectedMode = app(CleaningRoomModeAllocation::class)->selectedMode($roomModeCounts);
            // Non-room tariffs retain the existing default mode. A mixed
            // room booking uses regular for these independent extras.
            if ($mode !== ($selectedMode === 'deep' ? 'deep' : 'regular')) {
                throw new \DomainException('INVALID_ROOM_MODE_ALLOCATION');
            }
            // Whole-room selections cannot be combined with ambiguous room-wide custom scopes.
            if (array_intersect_key($scopeSelections, $roomModeCounts) !== []) {
                throw new \DomainException('ROOM_MODE_CUSTOM_SCOPE_UNSUPPORTED');
            }
        }
        $items = $catalog->items->keyBy('item_key');
        $equipmentRequests = app(CleaningV3EquipmentPreviewService::class)->requests($items, $normalized);
        $lines = [];
        $resolvedScopes = [];
        foreach ($fields as $field) {
            $key = $field['key'];
            if (! array_key_exists($key, $normalized)) {
                continue;
            }
            $item = $items->get($key);
            if ($item === null) {
                throw new \DomainException('V3_PUBLISHED_TARIFF_ITEM_UNAVAILABLE');
            }
            if ($item->source_type === 'equipment') {
                continue;
            }
            // Non-payable metadata is validated above, not included in costs.
            if ($item->tariffRules->where('is_enabled', true)->isEmpty()) {
                if (in_array($field['componentId'], ['numeric', 'stepper'], true)) {
                    throw new \DomainException('V3_PUBLISHED_TARIFF_COVERAGE_MISSING');
                }
                continue;
            }
            if (! in_array($field['componentId'], ['numeric', 'stepper'], true)) {
                throw new \DomainException('V3_FORM_PRICING_RULE_UNSUPPORTED');
            }
            if (isset($roomModeCounts[$key])) {
                $row = $roomModeCounts[$key];
                if ($row['regular'] > 0) {
                    $lines[] = ['itemKey' => $key, 'cleaningMode' => 'regular',
                        'scopeKey' => 'whole', 'quantity' => (string) $row['regular']];
                }
                $scopeCounts = [];
                foreach ($row['deepScopes'] ?? array_fill(0, $row['deep'], ['whole']) as $scopes) {
                    foreach ($scopes as $scope) {
                        $scopeCounts[$scope] = ($scopeCounts[$scope] ?? 0) + 1;
                    }
                }
                ksort($scopeCounts, SORT_STRING);
                foreach ($scopeCounts as $scope => $count) {
                    $lines[] = ['itemKey' => $key, 'cleaningMode' => 'deep',
                        'scopeKey' => $scope, 'quantity' => (string) $count];
                }
                continue;
            }
            $scopes = ['whole'];
            if ($mode === 'deep') {
                $allowed = array_column($field['deepScopeChoices'], 'key');
                $scopes = array_key_exists($key, $scopeSelections) ? $scopeSelections[$key] : ['whole'];
                if (! is_array($scopes) || ! array_is_list($scopes)
                    || $scopes === [] || count($scopes) > 30) {
                    throw new \DomainException('INVALID_V3_SCOPE_SELECTIONS');
                }
                foreach ($scopes as $scope) {
                    if (! is_string($scope) || ! in_array($scope, $allowed, true)) {
                        throw new \DomainException('V3_FORM_PRICING_RULE_UNSUPPORTED');
                    }
                }
                if (count(array_unique($scopes)) !== count($scopes)
                    || (in_array('whole', $scopes, true) && count($scopes) !== 1)) {
                    throw new \DomainException('INVALID_V3_SCOPE_SELECTIONS');
                }
                sort($scopes, SORT_STRING);
                $resolvedScopes[$key] = $scopes;
            } elseif (! in_array($mode, $field['wholePreviewModes'], true)) {
                throw new \DomainException('V3_FORM_PRICING_RULE_UNSUPPORTED');
            }
            $quantity = (string) $normalized[$key];
            foreach ($scopes as $scope) {
                $lines[] = ['itemKey' => $key, 'cleaningMode' => $mode,
                    'scopeKey' => $scope, 'quantity' => $quantity];
            }
        }
        if (array_diff_key($scopeSelections, $resolvedScopes) !== []) {
            throw new \DomainException('INVALID_V3_SCOPE_SELECTIONS');
        }
        ksort($resolvedScopes);
        if ($lines === []) {
            throw new \DomainException('V3_FORM_HAS_NO_PRICED_ITEMS');
        }

        $result = $this->prepare($catalog, $digest, $lines, $roomModeCounts !== null);
        $materials = app(CleaningV3MaterialSupply::class)->options($catalog, $fields, $normalized, $mode, $resolvedScopes, $roomModeCounts);

        return [
            ...$result,
            'equipmentRequests' => $equipmentRequests,
            ...($materials === null ? [] : ['materialsPreview' => $materials]),
            'cleaningMode' => $mode,
            ...($roomModeCounts === null ? [] : [
                'roomModeCounts' => $roomModeCounts,
                'roomCleaningMode' => app(CleaningRoomModeAllocation::class)->selectedMode($roomModeCounts),
            ]),
            'propertyKey' => $propertyKey,
            'pricedItemKeys' => array_values(array_unique(array_column($lines, 'itemKey'))),
            'scopeSelections' => $resolvedScopes,
            'formFingerprint' => hash('sha256', json_encode([
                'catalogVersionKey' => $catalog->version_key,
                'catalogRevision' => $digest,
                'cleaningMode' => $mode,
                'propertyKey' => $propertyKey,
                'answers' => $normalized,
                'scopeSelections' => $resolvedScopes,
                ...($roomModeCounts === null ? [] : ['roomModeCounts' => $roomModeCounts]),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
    }

    private function roundMinutes(string $decimal): int
    {
        if (! extension_loaded('bcmath')
            || bccomp($decimal, '0', 4) <= 0
            || bccomp($decimal, '480', 4) > 0) {
            throw new CleaningV3CapacityException('CAPACITY_INFEASIBLE');
        }

        $rounded = bcadd($decimal, '0', 0);

        return (int) (bccomp($decimal, $rounded, 4) > 0
            ? bcadd($rounded, '1', 0)
            : $rounded);
    }
}
