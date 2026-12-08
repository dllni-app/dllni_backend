<?php

declare(strict_types=1);

use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app()->setLocale('ar');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $adminRole = Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $this->actingAs($admin);
});

it('exposes system alerts in the support navigation for authorized administrators', function (): void {
    expect(SystemAlertResource::shouldRegisterNavigation())->toBeTrue()
        ->and(SystemAlertResource::getNavigationGroup())->toBe(\App\Filament\Support\AdminNavigationGroup::support());
});

it('shows the system managers page in Arabic with role instead of phone', function (): void {
    $role = Role::findOrCreate('Customer Support', 'web');
    $manager = User::factory()->create([
        'name' => 'مدير دعم تجريبي',
        'email' => 'support-manager@example.com',
        'phone' => '+963944123456',
    ]);
    $manager->assignRole($role);

    $this->get(UserResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('مدراء النظام')
        ->assertSee('الاسم')
        ->assertSee('البريد الإلكتروني')
        ->assertSee('الدور')
        ->assertSee('دعم العملاء')
        ->assertDontSee('+963944123456');
});

it('translates the create system manager page and role options', function (): void {
    $role = Role::findOrCreate('Cleaning Ops Manager', 'web');

    $this->get(UserResource::getUrl('create', [], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('إضافة مدير نظام')
        ->assertSee('الاسم')
        ->assertSee('البريد الإلكتروني')
        ->assertSee('رقم الهاتف')
        ->assertSee('الدور')
        ->assertSee('كلمة المرور');

    Livewire::test(CreateUser::class)
        ->assertSchemaComponentExists('role_id', 'form', function ($component) use ($role): bool {
            return $component instanceof Select
                && ($component->getOptions()[$role->id] ?? null) === 'مدير عمليات التنظيف';
        });
});
