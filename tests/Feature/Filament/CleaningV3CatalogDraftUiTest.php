<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource;
use App\Filament\Resources\CleaningHomeTypes\Pages\ListCleaningHomeTypes;
use App\Filament\Support\CleaningCatalogPricingAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('prepares and reviews prices inside booking definitions without a separate versions resource', function (): void {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
    $url = CleaningHomeTypeResource::getUrl('index', isAbsolute: false);
    $this->get($url)->assertOk()->assertSee(__('cleaning_catalog.approval.prepare'));
    Livewire::test(ListCleaningHomeTypes::class)->callAction('preparePricing')->assertHasNoErrors();
    $draft = CleaningV3CatalogVersion::query()->where('status', 'draft')->firstOrFail();
    expect($draft->created_by)->toBe($admin->id)
        ->and($draft->published_at)->toBeNull()
        ->and($draft->published_digest)->toBeNull();
    $this->get(CleaningHomeTypeResource::getUrl('index', ['pricing' => $draft->id], isAbsolute: false))
        ->assertOk()->assertSee(__('cleaning_catalog.approval.back'));
    Livewire::test(ListCleaningHomeTypes::class)->callAction('reviewPricing', data: ['draft' => $draft->id])->assertHasNoErrors();
});

it('requires both catalog access and pricing review permission before rendering the editor', function (): void {
    $draft = CleaningV3CatalogVersion::query()->create(['title' => 'Restricted draft']);
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole(Role::findOrCreate('catalog_definition_reader', 'web'));
    $user->givePermissionTo(Permission::findOrCreate('cleaning-home-types.view', 'web'));
    $this->actingAs($user);
    expect(CleaningCatalogPricingAccess::canViewAny())->toBeFalse();
    $this->get(CleaningHomeTypeResource::getUrl('index', ['pricing' => $draft->id], isAbsolute: false))->assertForbidden();
    $user->givePermissionTo(Permission::findOrCreate('cleaning-v3-catalog.view', 'web'));
    expect(CleaningCatalogPricingAccess::canViewAny())->toBeTrue()
        ->and(CleaningCatalogPricingAccess::canEdit($draft))->toBeFalse()
        ->and(CleaningCatalogPricingAccess::canCreate())->toBeFalse();
});
