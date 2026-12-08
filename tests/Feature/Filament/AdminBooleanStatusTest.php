<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningMaterials\Pages\ListCleaningMaterials;
use App\Filament\Support\AdminBooleanStatus;
use App\Models\User;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningMaterial;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningMaterialUnit;
use Spatie\Permission\Models\Role;

it('uses semantic colors and localized text for both true and false states', function (): void {
    foreach (['ar', 'en'] as $locale) {
        app()->setLocale($locale);
        foreach ([
            'is_low_stock' => ['low_stock', 'sufficient_stock', 'warning', 'success'],
            'is_suspended' => ['suspended', 'not_suspended', 'danger', 'gray'],
            'is_active' => ['active', 'inactive', 'success', 'gray'],
            'is_available' => ['available', 'unavailable', 'success', 'gray'],
            'is_default' => ['default', 'not_default', 'gray', 'gray'],
            'is_featured' => ['featured', 'not_featured', 'gray', 'gray'],
            'is_repeatable' => ['repeatable', 'not_repeatable', 'gray', 'gray'],
            'has_active_assignment' => ['active_assignment', 'no_active_assignment', 'gray', 'gray'],
        ] as $meaning => [$yes, $no, $yesColor, $noColor]) {
            foreach ([true, 1, '1'] as $state) {
                expect(AdminBooleanStatus::label($meaning, $state))->toBe(__('admin_boolean_status.'.$yes))
                    ->and(AdminBooleanStatus::color($meaning, $state))->toBe($yesColor);
            }
            foreach ([false, 0, '0'] as $state) {
                expect(AdminBooleanStatus::label($meaning, $state))->toBe(__('admin_boolean_status.'.$no))
                    ->and(AdminBooleanStatus::color($meaning, $state))->toBe($noColor);
            }
            expect(AdminBooleanStatus::label($meaning, null))->toBe(__('admin_boolean_status.unknown'))
                ->and(AdminBooleanStatus::color($meaning, null))->toBe('gray');
        }
    }
});

it('renders sufficient and low cleaning stock without ambiguous boolean icons', function (): void {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
    app()->setLocale('en');

    $unit = CleaningMaterialUnit::query()->create(['name' => 'Liter', 'code' => 'semantic-liter', 'symbol' => 'L', 'is_active' => true]);
    $type = CleaningMaterialType::query()->create(['name' => 'Cleaner', 'cleaning_material_unit_id' => $unit->id, 'price_per_unit' => 10, 'is_active' => true]);
    $low = CleaningMaterial::query()->create(['name' => 'Bottle A', 'cleaning_material_type_id' => $type->id, 'stock_quantity' => 2, 'low_stock_threshold' => 2, 'is_active' => true]);
    $enough = CleaningMaterial::query()->create(['name' => 'Bottle B', 'cleaning_material_type_id' => $type->id, 'stock_quantity' => 10, 'low_stock_threshold' => 2, 'is_active' => true]);

    Livewire::test(ListCleaningMaterials::class)
        ->assertCanSeeTableRecords([$low, $enough])
        ->assertSee(__('admin_boolean_status.stock_status'))
        ->assertSee(__('admin_boolean_status.low_stock'))
        ->assertSee(__('admin_boolean_status.sufficient_stock'))
        ->filterTable('low_stock', true)
        ->assertCanSeeTableRecords([$low])->assertCanNotSeeTableRecords([$enough])
        ->filterTable('low_stock', false)
        ->assertCanSeeTableRecords([$enough])->assertCanNotSeeTableRecords([$low]);
});
