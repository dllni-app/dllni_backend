<?php

declare(strict_types=1);

use App\Filament\Pages\PlatformOperationsDashboard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function platformDashboardUser(string $roleName): User
{
    $role = Role::findOrCreate($roleName, 'web');
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user->fresh();
}

it('renders cross-domain attention sections for an admin', function (): void {
    $admin = platformDashboardUser('admin');
    $this->actingAs($admin);

    $restaurantOrder = Order::factory()->create([
        'order_number' => 'REST-DASH-LATE',
        'status' => 'preparing',
        'estimated_ready_at' => now()->subMinutes(20),
    ]);

    $restaurantOrder->forceFill([
        'accepted_at' => now()->subHour(),
        'preparing_at' => now()->subMinutes(50),
    ])->saveQuietly();

    $company = DeliveryCompany::factory()->create(['name' => 'Dashboard Delivery']);
    DeliveryOrder::factory()->create([
        'company_id' => $company->id,
        'order_number' => 'DEL-DASH-STOPPED',
        'status' => 'stopped',
        'stopped_at' => now(),
        'stop_reason' => 'No eligible drivers',
    ]);

    $this->get(PlatformOperationsDashboard::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('مركز عمليات المنصة')
        ->assertSee('المطاعم')
        ->assertSee('التوصيل')
        ->assertSee('REST-DASH-LATE')
        ->assertSee('DEL-DASH-STOPPED');
});

it('does not leak operational sections to a panel role without domain permissions', function (): void {
    $support = platformDashboardUser('Customer Support');
    $this->actingAs($support);

    $this->get(PlatformOperationsDashboard::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('لا توجد أقسام تشغيلية متاحة ضمن صلاحيات هذا الحساب.')
        ->assertDontSee('فتح قسم المطاعم')
        ->assertDontSee('فتح قسم السوبرماركت')
        ->assertDontSee('فتح قسم التوصيل');
});

it('shows only explicitly permitted operational domains to a non-admin role', function (): void {
    $support = platformDashboardUser('Customer Support');
    $support->givePermissionTo(Permission::findOrCreate('restaurant_orders.view', 'web'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($support->fresh());

    $this->get(PlatformOperationsDashboard::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('المطاعم')
        ->assertSee('فتح قسم المطاعم')
        ->assertDontSee('فتح قسم السوبرماركت')
        ->assertDontSee('فتح قسم التوصيل');
});


it('counts the complete attention queues while limiting dashboard previews and ignoring routine ready pickups', function (): void {
    $this->actingAs(platformDashboardUser('admin'));

    foreach (range(1, 7) as $index) {
        Order::factory()->create([
            'order_number' => 'HOME-LATE-'.$index,
            'status' => 'preparing',
            'estimated_ready_at' => now()->subMinutes($index),
        ]);
    }

    \Modules\Supermarket\Models\SmOrder::factory()->create([
        'order_number' => 'HOME-SM-READY',
        'status' => 'ready_for_pickup',
        'ready_for_pickup_at' => now(),
    ]);
    \Modules\Supermarket\Models\SmOrder::factory()->create([
        'order_number' => 'HOME-SM-LATE',
        'status' => 'preparing',
        'estimated_ready_at' => now()->subMinutes(15),
    ]);

    $widget = new \App\Filament\Widgets\PlatformOperationsOverviewWidget();
    $data = (new \ReflectionMethod($widget, 'getViewData'))->invoke($widget);
    $sections = collect($data['sections'])->keyBy('title');

    expect($sections->keys()->all())->toContain('المطاعم', 'السوبرماركت', 'التنظيف', 'التوصيل')
        ->and($sections['المطاعم']['attentionCount'])->toBe(7)
        ->and($sections['المطاعم']['items'])->toHaveCount(3)
        ->and($sections['السوبرماركت']['attentionCount'])->toBe(1)
        ->and($sections['السوبرماركت']['items'][0]['label'])->toContain('HOME-SM-LATE');

    $this->get(PlatformOperationsDashboard::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('فتح قسم التنظيف')
        ->assertSee('HOME-SM-LATE')
        ->assertDontSee('HOME-SM-READY');
});

it('does not show cleaning bookings or support queues to a system-alert-only operator', function (): void {
    $viewer = platformDashboardUser('Customer Support');
    $viewer->givePermissionTo(Permission::findOrCreate('system_alerts.view', 'web'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($viewer->fresh());

    $this->get(PlatformOperationsDashboard::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('تنبيهات النظام المفتوحة')
        ->assertDontSee('فتح قسم التنظيف')
        ->assertDontSee('بلاغات عاجلة');

    expect(\App\Filament\Pages\CleaningOverview::shouldRegisterNavigation())->toBeFalse();

    $data = (new \App\Filament\Pages\CleaningOverview())->getViewData();
    expect($data['bookings'])->toBeNull()
        ->and($data['alerts'])->not->toBeNull()
        ->and(method_exists(\App\Filament\Pages\CleaningOverview::class, 'resolveAlert'))->toBeFalse();
});


it('gives catalog-only supermarket operators a useful section landing page', function (): void {
    $viewer = platformDashboardUser('Customer Support');
    $viewer->givePermissionTo(Permission::findOrCreate('supermarket_catalog.view', 'web'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($viewer->fresh());

    $data = (new \App\Filament\Pages\SupermarketSectionHub())->getViewData();
    expect($data['overviewKpis'])->toBeEmpty()
        ->and($data['attentionGroups'])->toBeEmpty()
        ->and($data['catalogUrl'])->toBe(\App\Filament\Resources\MasterProducts\MasterProductResource::getUrl('index'));

    $this->get(\App\Filament\Pages\SupermarketSectionHub::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee(__('supermarket_admin.master_products'));
});
