<?php

declare(strict_types=1);

use Modules\Cleaning\Models\CleaningMaterial;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningMaterialTypeQuantityRule;
use Modules\Cleaning\Models\CleaningMaterialUnit;
use Modules\Cleaning\Services\CleaningMaterialQuoteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('quotes only missing materials and keeps legacy all-material selection compatible', function (): void {
    $unit = CleaningMaterialUnit::query()->create([
        'name' => 'Bottle', 'code' => 'missing-test-'.fake()->unique()->numerify('#####'),
        'symbol' => 'b', 'is_active' => true,
    ]);
    $types = [];
    foreach ([10.0, 20.0] as $price) {
        $type = CleaningMaterialType::query()->create([
            'name' => 'Missing material '.fake()->unique()->numerify('#####'),
            'cleaning_material_unit_id' => $unit->id,
            'price_per_unit' => $price,
            'is_active' => true,
        ]);
        CleaningMaterialTypeQuantityRule::query()->create([
            'cleaning_material_type_id' => $type->id,
            'room_type' => 'bedroom', 'room_size' => 'small',
            'cleaning_mode' => 'regular',
            'quantity_per_room' => 1,
            'is_active' => true, 'requires_admin_resolution' => false,
        ]);
        CleaningMaterial::query()->create([
            'name' => 'Material stock '.fake()->unique()->numerify('#####'),
            'cleaning_material_type_id' => $type->id,
            'stock_quantity' => 10,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);
        $types[] = $type;
    }

    $details = [
        'cleaning_mode' => 'regular',
        'room_size_breakdown' => ['bedroom' => ['small' => 1]],
    ];
    $service = app(CleaningMaterialQuoteService::class);

    $missingOne = $service->quote($details, [(int) $types[0]->id]);
    expect($missingOne['lines'])->toHaveCount(1)
        ->and($missingOne['lines'][0]['materialTypeId'])->toBe((int) $types[0]->id)
        ->and($missingOne['total'])->toBe(10.0);

    $missingOther = $service->quote($details, [(int) $types[1]->id]);
    expect($missingOther['lines'])->toHaveCount(1)
        ->and($missingOther['total'])->toBe(20.0);

    $allSelected = $service->quote($details, [(int) $types[0]->id, (int) $types[1]->id]);
    expect($allSelected['lines'])->toHaveCount(2)
        ->and($allSelected['total'])->toBe(30.0);

    $nothingMissing = $service->quote($details, []);
    expect($nothingMissing['lines'])->toBeEmpty()
        ->and($nothingMissing['total'])->toBe(0.0);

    // The original requestMaterials:true without a list still quotes all types.
    $legacy = $service->quote($details);
    expect(count($legacy['lines']))->toBeGreaterThanOrEqual(2)
        ->and($legacy['total'])->toBeGreaterThanOrEqual(30.0);
});

it('rejects ambiguous material rules and preserves specific rules over defaults', function (): void {
    $unit = CleaningMaterialUnit::query()->create([
        'name' => 'Liters', 'code' => 'rule-conflict-liter', 'symbol' => 'l', 'is_active' => true,
    ]);
    $type = CleaningMaterialType::query()->create([
        'name' => 'Rule conflict test', 'cleaning_material_unit_id' => $unit->id,
        'price_per_unit' => 100, 'is_active' => true,
    ]);
    $base = [
        'cleaning_material_type_id' => $type->id, 'room_type' => null, 'room_size' => null,
        'cleaning_mode' => 'regular', 'quantity_per_room' => 0.100,
        'is_active' => true, 'requires_admin_resolution' => false,
    ];
    CleaningMaterialTypeQuantityRule::query()->create($base);
    $specific = CleaningMaterialTypeQuantityRule::query()->create(array_replace($base, [
        'room_type' => 'bedroom', 'quantity_per_room' => 0.125,
    ]));
    $conflict = array_replace($base, ['room_size' => 'small', 'quantity_per_room' => 0.250]);
    expect(fn () => CleaningMaterialTypeQuantityRule::query()->create($conflict))
        ->toThrow(ValidationException::class);
    expect(fn () => CleaningMaterialTypeQuantityRule::query()->create(array_replace($base, ['quantity_per_room' => 0.1234])))
        ->toThrow(ValidationException::class);
    expect(fn () => CleaningMaterialTypeQuantityRule::query()->create($base))
        ->toThrow(ValidationException::class);

    // Editing the same record is permitted and higher-specificity overrides remain valid.
    $specific->update(['quantity_per_room' => 0.150]);
    CleaningMaterialTypeQuantityRule::query()->create(array_replace($base, [
        'room_type' => 'bedroom', 'room_size' => 'medium', 'quantity_per_room' => 0.175,
    ]));
    $details = ['cleaning_mode' => 'regular', 'room_size_breakdown' => ['bedroom' => ['small' => 2, 'medium' => 1]]];
    $quote = app(CleaningMaterialQuoteService::class)->quote($details, [$type->id], false);
    expect($quote['lines'][0]['quantity'])->toBe(0.475)
        ->and($quote['total'])->toBe(47.5);

    // Historical or bulk-imported data can bypass Eloquent; do not quote a
    // nondeterministic amount even when the write-time guard was bypassed.
    DB::table('cleaning_material_type_quantity_rules')->insert($conflict + ['created_at' => now(), 'updated_at' => now()]);
    expect(fn () => app(CleaningMaterialQuoteService::class)->quote($details, [$type->id], false))
        ->toThrow(InvalidArgumentException::class, 'Ambiguous cleaning material quantity rules');
});
