<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningMaterialQuoteService;
use Modules\Cleaning\Services\CleaningRoomModeAllocation;
use Modules\Cleaning\Services\CleaningV3PublishedWorkloadPreviewService;
use Modules\Cleaning\Services\CleaningV3ScheduledWorkloadPreviewService;
use Modules\Cleaning\Services\CleaningV3WorkRequirements;

uses(RefreshDatabase::class);

function mixedRoomCatalog(bool $partial = false): array
{
    $room = CleaningRoomType::query()->create([
        'code' => 'qa_mixed_bedroom', 'name' => 'Bedroom',
        'is_active' => true, 'regular_hourly_rate' => 100,
        'deep_hourly_rate' => 200,
    ]);
    $catalog = CleaningV3CatalogVersion::query()->create(['title' => 'Mixed room allocation']);
    $item = $catalog->items()->create([
        'item_key' => 'room.qa_bedroom.medium', 'source_type' => 'room',
        'source_id' => $room->id, 'label_ar' => 'Bedroom - medium',
        'measurement_mode' => 'count', 'required' => false, 'is_enabled' => true,
        'input_rules' => ['min' => 1, 'max' => 10, 'step' => 1,
            'materialRoomSize' => 'medium', 'materialRoomCode' => 'qa_mixed_bedroom'],
    ]);
    foreach (['regular' => ['100.00', '30.00'], 'deep' => ['250.00', '60.00']] as $mode => [$price, $minutes]) {
        $item->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
            'quantity_min' => '0', 'quantity_max' => '11',
            'unit_price' => $price, 'unit_effort_minutes' => $minutes, 'is_enabled' => true,
        ]);
    }
    if ($partial) {
        foreach (['floor' => ['40.00', '10.00'], 'walls' => ['75.00', '15.00']] as $scope => [$price, $minutes]) {
            $item->tariffRules()->create([
                'rule_key' => $scope, 'cleaning_mode' => 'deep', 'scope_key' => $scope,
                'quantity_min' => '1', 'quantity_max' => '11',
                'unit_price' => $price, 'unit_effort_minutes' => $minutes, 'is_enabled' => true,
            ]);
        }
    }
    $digest = str_repeat('c', 64);
    DB::table('cleaning_v3_catalog_versions')->where('id', $catalog->id)
        ->update(['status' => 'published', 'published_digest' => $digest, 'published_at' => now()]);

    return [$catalog->fresh(), $digest, $item->item_key];
}

test('mixed identical rooms use their own tariff and effort without losing task identity', function (): void {
    [$catalog, $digest, $key] = mixedRoomCatalog();
    $service = app(CleaningV3PublishedWorkloadPreviewService::class);
    $counts = [$key => ['regular' => 1, 'deep' => 2]];
    $mixed = $service->previewForm($catalog, $digest, [$key => 3], 'regular', requestedWorkers: 1, roomModeCounts: $counts);
    expect($mixed['estimatedBaseAmountSyp'])->toBe('600.00')
        ->and($mixed['estimatedEffortMinutes'])->toBe('150.00')
        ->and($mixed['roomModeCounts'])->toBe($counts)
        ->and($mixed['roomCleaningMode'])->toBe('mixed')
        ->and($mixed['capacity']['workerLoads'][0]['effortMinutes'])->toBe(150)
        ->and($mixed['canBook'])->toBeFalse();
    $legacy = $service->previewForm($catalog, $digest, [$key => 3], 'regular', requestedWorkers: 1);
    expect($legacy['estimatedBaseAmountSyp'])->toBe('300.00')
        ->and($legacy['formFingerprint'])->not->toBe($mixed['formFingerprint']);
    $check = app(CleaningV3ScheduledWorkloadPreviewService::class)->check(
        $catalog, $digest, [$key => 3], 'regular', [], null, [[
            'appointmentKey' => 'appointment-1',
            'visits' => [[
                'occurrenceKey' => 'visit-1', 'requiredWorkers' => 1,
                'durationMinutes' => 150, 'scheduledDate' => '2027-01-20',
                'scheduledTime' => '08:00', 'startAt' => '2027-01-20T05:00:00Z',
                'endAt' => '2027-01-20T07:30:00Z',
            ]],
        ]], roomModeCounts: $counts,
    );
    $groups = collect($check['visits'][0]['taskGroups'])->keyBy('cleaningMode');
    expect($groups->count())->toBe(2)
        ->and($groups['regular']['quantity'])->toBe('1.00')
        ->and($groups['deep']['quantity'])->toBe('2.00')
        ->and($check['totalEstimatedBaseAmountSyp'])->toBe('600.00');
    $requirements = app(CleaningV3WorkRequirements::class);
    $snapshot = ['workRequirementsDigests' => $requirements->digests($check)];
    $requirements->assertCapacity($snapshot, $check);
    $check['visits'][0]['taskGroups'][0]['cleaningMode'] = 'regular';
    expect(fn () => $requirements->assertCapacity($snapshot, $check))->toThrow(DomainException::class);
});

test('allocation must conserve every selected room and cannot add unknown fields or unsupported modes', function (): void {
    [$catalog, $digest, $key] = mixedRoomCatalog();
    $service = app(CleaningV3PublishedWorkloadPreviewService::class);
    foreach ([
        [],
        [$key => ['regular' => 1, 'deep' => 0]],
        [$key => ['regular' => 1, 'deep' => '1']],
        [$key => ['regular' => 3, 'deep' => -1]],
        [$key => ['regular' => 1, 'deep' => 1], 'unknown.room' => ['regular' => 1, 'deep' => 0]],
    ] as $invalid) {
        expect(fn () => $service->previewForm($catalog, $digest, [$key => 2], 'regular', roomModeCounts: $invalid))
            ->toThrow(DomainException::class, 'INVALID_ROOM_MODE_ALLOCATION');
    }
    $fields = [['key' => $key, 'sourceType' => 'room', 'measurementMode' => 'count',
        'componentId' => 'stepper', 'wholePreviewModes' => ['regular']]];
    expect(fn () => app(CleaningRoomModeAllocation::class)->normalize($fields, [$key => 2], [$key => ['regular' => 1, 'deep' => 1]]))
        ->toThrow(DomainException::class, 'ROOM_MODE_TARIFF_UNAVAILABLE');
});

test('material needs are accumulated across modes and rounded once for the whole appointment', function (): void {
    $rules = [
        (object) ['room_type' => 'bedroom', 'room_size' => 'medium', 'cleaning_mode' => 'regular', 'quantity_per_room' => '0.200'],
        (object) ['room_type' => 'bedroom', 'room_size' => 'medium', 'cleaning_mode' => 'deep', 'quantity_per_room' => '0.350'],
    ];
    $service = app(CleaningMaterialQuoteService::class);
    $rooms = ['regular' => ['bedroom' => ['medium' => 1]], 'deep' => ['bedroom' => ['medium' => 2]]];
    expect($service->snapshotQuantityForModes($rules, $rooms, 'bottle'))->toBe('1.000')
        ->and($service->snapshotQuantityForModes($rules, $rooms, 'liter'))->toBe('0.900')
        ->and($service->snapshotQuantityForModes($rules, $rooms, 'liter', '0.10000'))->toBe('1.000')
        ->and($service->snapshotQuantity($rules, ['bedroom' => ['medium' => 2]], 'deep', 'liter'))->toBe('0.700');
});

test('partial deep scopes are exact per room, canonical and priced only by published component tariffs', function (): void {
    [$catalog, $digest, $key] = mixedRoomCatalog(true);
    $service = app(CleaningV3PublishedWorkloadPreviewService::class);
    $counts = [$key => ['regular' => 1, 'deep' => 3,
        'deepScopes' => [['whole'], ['walls', 'floor'], ['floor']]]];
    $prepared = $service->prepareForm($catalog, $digest, [$key => 4], 'regular', roomModeCounts: $counts);
    expect($prepared['estimatedBaseAmountSyp'])->toBe('505.00')
        ->and($prepared['estimatedEffortMinutes'])->toBe('125.00')
        ->and($prepared['roomModeCounts'][$key]['deepScopes'])->toBe([['floor'], ['floor', 'walls'], ['whole']]);
    $reordered = [$key => ['deepScopes' => [['floor'], ['floor', 'walls'], ['whole']], 'deep' => 3, 'regular' => 1]];
    expect($service->prepareForm($catalog, $digest, [$key => 4], 'regular', roomModeCounts: $reordered)['formFingerprint'])
        ->toBe($prepared['formFingerprint']);
    foreach ([
        [['whole'], ['whole']],
        [['whole'], ['floor', 'whole'], ['floor']],
        [['whole'], ['floor', 'floor'], ['walls']],
        [['whole'], [], ['floor']],
    ] as $invalid) {
        expect(fn () => $service->prepareForm($catalog, $digest, [$key => 4], 'regular',
            roomModeCounts: [$key => ['regular' => 1, 'deep' => 3, 'deepScopes' => $invalid]]))
            ->toThrow(DomainException::class, 'INVALID_ROOM_MODE_ALLOCATION');
    }
    expect(fn () => $service->prepareForm($catalog, $digest, [$key => 4], 'regular',
        roomModeCounts: [$key => ['regular' => 1, 'deep' => 3, 'deepScopes' => [['whole'], ['unpublished'], ['floor']]]]))
        ->toThrow(DomainException::class, 'ROOM_MODE_TARIFF_UNAVAILABLE');
    $legacy = $service->prepareForm($catalog, $digest, [$key => 2], 'deep',
        roomModeCounts: [$key => ['regular' => 0, 'deep' => 2]]);
    $explicit = $service->prepareForm($catalog, $digest, [$key => 2], 'deep',
        roomModeCounts: [$key => ['regular' => 0, 'deep' => 2, 'deepScopes' => [['whole'], ['whole']]]]);
    expect($explicit['formFingerprint'])->toBe($legacy['formFingerprint']);
});

test('partial allocation does not guess platform material requirements', function (): void {
    $service = app(\Modules\Cleaning\Services\CleaningV3MaterialSupply::class);
    $unavailable = ['available' => false, 'items' => []];
    expect($service->select($unavailable, ['choice' => 'customer_all', 'materialTypeIds' => []])['totalAmountSyp'])->toBe('0.00');
    foreach ([
        ['choice' => 'platform_all', 'materialTypeIds' => []],
        ['choice' => 'platform_missing', 'materialTypeIds' => [1]],
    ] as $selection) {
        expect(fn () => $service->select($unavailable, $selection))
            ->toThrow(DomainException::class, 'V3_MATERIAL_ROOM_MAPPING_UNAVAILABLE');
    }
});