<?php

declare(strict_types=1);

use App\Filament\Pages\PlatformOperationsDashboard;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(filament()->getPanel('admin'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('does not register a worker compliance server settings page in the admin panel', function (): void {
    expect(Route::has('filament.admin.pages.worker-compliance-settings'))->toBeFalse()
        ->and(Filament::getPanel('admin')->getPages())->not->toContain('App\Filament\Pages\WorkerComplianceSettings');

    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);

    $this->get('/admin/worker-compliance-settings')->assertNotFound();
    $this->get(PlatformOperationsDashboard::getUrl(isAbsolute: false))
        ->assertSuccessful()
        ->assertDontSee('إعدادات مراقبة التزام العاملين')
        ->assertDontSee('Worker Compliance Settings')
        ->assertDontSee('worker-compliance-settings');
});

it('does not expose server settings even to staff authorized to manage individual pilot enrollment', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Cleaning Ops Manager', 'web'));
    $user->givePermissionTo(Permission::findOrCreate('cleaning.worker_compliance.configure', 'web'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($user->fresh());

    expect($user->fresh()->can('cleaning.worker_compliance.configure'))->toBeTrue();

    $this->get('/admin/worker-compliance-settings')->assertNotFound();
});
