<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningEquipmentReservations\Pages\ListCleaningEquipmentReservations;
use App\Filament\Resources\CleaningMaterialKits\Pages\ListCleaningMaterialKits;
use App\Filament\Resources\CleaningMaterialMovements\Pages\ListCleaningMaterialMovements;
use App\Filament\Resources\CleaningMaterials\Pages\ListCleaningMaterials;
use App\Filament\Resources\CleaningSpecialServiceEquipment\Pages\ListCleaningSpecialServiceEquipment;
use App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingMaterial;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;
use Modules\Cleaning\Models\CleaningBookingSpecialService;
use Modules\Cleaning\Models\CleaningEquipmentReservation;
use Modules\Cleaning\Models\CleaningMaterial;
use Modules\Cleaning\Models\CleaningMaterialInventoryMovement;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningMaterialUnit;
use Modules\Cleaning\Models\CleaningSpecialService;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    app()->setLocale('en');
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
});

it('shows direct and legacy equipment booking references, actual custodians and return-review filters', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    $legacy = \Tests\Support\HistoricalCleaningBookingFixture::create();
    $supervisor = User::factory()->create(['name' => 'Demo Supervisor']);
    $worker = Worker::factory()->create();
    $service = CleaningSpecialService::query()->create([
        'name' => 'Equipment test', 'slug' => 'equipment-test', 'pricing_unit' => 'piece',
        'base_unit_price' => 100, 'is_active' => true,
    ]);
    $line = CleaningBookingSpecialService::query()->create([
        'cleaning_booking_id' => $legacy->id, 'cleaning_special_service_id' => $service->id,
        'service_name' => $service->name, 'pricing_unit' => 'piece', 'dirtiness_level' => 'normal',
        'quantity' => 1, 'base_unit_price' => 100, 'price_multiplier' => 1, 'total_price' => 100,
    ]);
    $asset = CleaningSpecialServiceEquipment::query()->create(['name' => 'Demo extractor', 'asset_code' => 'EX-01', 'status' => 'in_use', 'is_active' => true]);
    $direct = CleaningEquipmentReservation::query()->create([
        'cleaning_booking_id' => $booking->id, 'cleaning_special_service_equipment_id' => $asset->id,
        'supervisor_user_id' => $supervisor->id, 'reserved_from' => now()->subHour(),
        'reserved_until' => now()->addHour(), 'status' => 'return_pending_confirmation',
    ]);
    $older = CleaningEquipmentReservation::query()->create([
        'cleaning_booking_special_service_id' => $line->id, 'cleaning_special_service_equipment_id' => $asset->id,
        'worker_id' => $worker->id, 'reserved_from' => now()->subDays(2), 'reserved_until' => now()->subDay(),
        'status' => 'returned',
    ]);
    Livewire::test(ListCleaningEquipmentReservations::class)
        ->assertCanSeeTableRecords([$direct])->assertCanNotSeeTableRecords([$older])
        ->set('activeTab', 'return_review')->assertCanSeeTableRecords([$direct])->assertCanNotSeeTableRecords([$older])
        ->set('activeTab', 'reserved')->assertCanNotSeeTableRecords([$direct, $older])
        ->set('activeTab', 'all')->assertCanSeeTableRecords([$direct, $older])
        ->assertSee(CleaningBooking::displayNumber($booking->booking_number))
        ->assertSee(CleaningBooking::displayNumber($legacy->booking_number))
        ->assertSee(CleaningBookingResource::getUrl('view', ['record' => $booking]))
        ->assertSee('Demo Supervisor')->assertSee($worker->user->name)
        ->searchTable('EX-01')->assertCanSeeTableRecords([$direct, $older])
        ->searchTable(CleaningBooking::displayNumber($booking->booking_number))
        ->assertCanSeeTableRecords([$direct])->assertCanNotSeeTableRecords([$older])
        ->searchTable('')->filterTable('return_review', 'pending')
        ->assertCanSeeTableRecords([$direct])->assertCanNotSeeTableRecords([$older]);
    Livewire::test(ListCleaningSpecialServiceEquipment::class)
        ->assertCanSeeTableRecords([$asset])
        ->filterTable('status', 'available')->assertCanNotSeeTableRecords([$asset]);
});

it('filters actual stock thresholds and shows business references on inventory movements and material kits', function (): void {
    $unit = CleaningMaterialUnit::query()->create(['name' => 'Liter', 'code' => 'test-liter', 'symbol' => 'L', 'is_active' => true]);
    $type = CleaningMaterialType::query()->create(['name' => 'Detergent', 'cleaning_material_unit_id' => $unit->id, 'price_per_unit' => 10, 'is_active' => true]);
    $material = CleaningMaterial::query()->create(['name' => 'Low stock', 'cleaning_material_type_id' => $type->id, 'stock_quantity' => 2, 'low_stock_threshold' => 2, 'is_active' => true]);
    $other = CleaningMaterial::query()->create(['name' => 'Enough stock', 'cleaning_material_type_id' => $type->id, 'stock_quantity' => 10, 'low_stock_threshold' => 2, 'is_active' => true]);
    Livewire::test(ListCleaningMaterials::class)->filterTable('low_stock', true)
        ->assertCanSeeTableRecords([$material])->assertCanNotSeeTableRecords([$other]);
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    $line = CleaningBookingMaterial::query()->create([
        'cleaning_booking_id' => $booking->id, 'cleaning_material_id' => $material->id,
        'cleaning_material_type_id' => $type->id, 'cleaning_material_unit_id' => $unit->id,
        'quantity' => 1, 'unit_price' => 10, 'total_price' => 10, 'inventory_status' => 'reserved',
    ]);
    $movement = CleaningMaterialInventoryMovement::query()->create([
        'cleaning_material_id' => $material->id, 'cleaning_booking_material_id' => $line->id,
        'movement_type' => 'reserved', 'quantity_delta' => -1, 'note' => 'Stock issued',
    ]);
    $kit = CleaningBookingMaterialKit::query()->create(['cleaning_booking_id' => $booking->id, 'status' => 'ready']);
    Livewire::test(ListCleaningMaterialMovements::class)
        ->assertCanSeeTableRecords([$movement])->assertSee(CleaningBooking::displayNumber($booking->booking_number))
        ->assertSee(CleaningBookingResource::getUrl('view', ['record' => $booking]))
        ->assertTableColumnDoesNotExist('reference_id')
        ->searchTable(CleaningBooking::displayNumber($booking->booking_number))->assertCanSeeTableRecords([$movement]);
    $receivedBooking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    $received = CleaningBookingMaterialKit::query()->create(['cleaning_booking_id' => $receivedBooking->id, 'status' => 'received']);
    Livewire::test(ListCleaningMaterialKits::class)
        ->assertCanSeeTableRecords([$kit])->assertCanNotSeeTableRecords([$received])
        ->set('activeTab', 'preparing')->assertCanNotSeeTableRecords([$kit, $received])
        ->set('activeTab', 'ready')->assertCanSeeTableRecords([$kit])->assertCanNotSeeTableRecords([$received])
        ->set('activeTab', 'all')->assertCanSeeTableRecords([$kit, $received])
        ->assertSee(CleaningBooking::displayNumber($booking->booking_number))
        ->searchTable(CleaningBooking::displayNumber($booking->booking_number))->assertCanSeeTableRecords([$kit]);
});

it('reviews pending catalog pricing in the existing workspace and retires both old admin resources', function (): void {
    $draft = CleaningV3CatalogVersion::query()->create(['title' => 'Draft for review']);
    $published = CleaningV3CatalogVersion::query()->create(['title' => 'Historical published']);
    DB::table('cleaning_v3_catalog_versions')->where('id', $published->id)->update(['status' => 'published', 'published_at' => now()]);
    $this->get(CleaningHomeTypeResource::getUrl('index', ['pricing' => $draft->id], isAbsolute: false))->assertOk();
    $this->get(CleaningHomeTypeResource::getUrl('index', ['pricing' => $published->id], isAbsolute: false))->assertNotFound();
    $this->get('/admin/cleaning-catalog/cleaning-v3-catalog-versions')->assertNotFound();
    expect($draft->fresh()->status)->toBe('draft');
    $this->get('/admin/cleaning-catalog/cleaning-services/1')->assertNotFound();
    $this->get('/admin/cleaning-catalog/cleaning-services')->assertNotFound();
    expect(\Illuminate\Support\Facades\Schema::hasTable('cleaning_services'))->toBeFalse();
});
