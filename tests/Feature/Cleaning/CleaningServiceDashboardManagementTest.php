<?php

declare(strict_types=1);

use App\Filament\Resources\ServiceAddons\ServiceAddonResource;
use Illuminate\Support\Facades\Schema;
use Modules\Cleaning\Models\CleaningSpecialService;

it('does not register retired general cleaning service administration or schema', function (): void {
    expect(\Illuminate\Support\Facades\Route::has('filament.admin.cleaning-catalog.resources.cleaning-services.index'))->toBeFalse()
        ->and(ServiceAddonResource::shouldRegisterNavigation())->toBeFalse();
    foreach (['cleaning_services', 'service_pricing', 'cleaning_booking_service', 'event_booking_service'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
});

it('serves the special service catalog and removes the old cleaning services API', function (): void {
    $special = CleaningSpecialService::query()->create([
        'name' => 'Canonical catalog service',
        'pricing_unit' => 'piece',
        'base_unit_price' => 100,
        'is_active' => true,
    ]);
    $this->getJson('/api/v1/cleaning/special-services?filter[search]=Canonical%20catalog%20service')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonFragment(['id' => $special->id, 'name' => $special->name, 'isActive' => true]);
    $this->getJson('/api/v1/cleaning-services')->assertNotFound();
    $this->getJson('/api/v1/cleaning-services/1/pricing')->assertNotFound();
});
