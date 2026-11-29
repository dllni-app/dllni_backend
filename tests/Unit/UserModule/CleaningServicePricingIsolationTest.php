<?php

declare(strict_types=1);

use Modules\Cleaning\Models\CleaningSpecialService;
use Modules\User\Services\UserCleaningOrderEstimationService;

it('does not include unrequested special service prices in ordinary room totals', function (): void {
    $service = app(UserCleaningOrderEstimationService::class);
    $propertyDetails = [
        'rooms' => 2,
        'bedrooms' => 1,
        'bathrooms' => 1,
        'living_room_size' => 'small',
    ];
    $before = $service->price('apartment', $propertyDetails, null, null);
    CleaningSpecialService::query()->create([
        'name' => 'Unrequested special service',
        'pricing_unit' => 'piece',
        'base_unit_price' => 999999,
        'is_active' => true,
    ]);
    $after = $service->price('apartment', $propertyDetails, null, null);
    expect($after['basePrice'])->toBe($before['basePrice'])
        ->and($after['addonsTotal'])->toBe(0.0)
        ->and($after['totalPrice'])->toBe($before['totalPrice'])
        ->and($after['serviceLines'])->toBe([]);
});
