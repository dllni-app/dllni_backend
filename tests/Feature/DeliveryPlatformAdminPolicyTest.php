<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DashboardPermissionsSeeder;
use Modules\Delivery\Database\Seeders\DeliveryPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Policies\DeliveryDriverPolicy;
use Modules\Delivery\Policies\DeliveryOrderPolicy;

uses(RefreshDatabase::class);

it('lets platform admins inspect delivery records across companies without breaking company isolation', function (): void {
    // Exercise the real delivery roles and fixtures without unrelated demo modules.
    $this->seed([
        DashboardPermissionsSeeder::class,
        DeliveryPermissionsSeeder::class,
        AdminUserSeeder::class,
    ]);

    $admin = User::query()->where('email', 'admin@admin.com')->firstOrFail();
    $primaryOwner = User::factory()->create(['is_active' => true]);
    $otherOwner = User::factory()->create(['is_active' => true]);
    $primaryOwner->assignRole('delivery_company_admin');
    $otherOwner->assignRole('delivery_company_admin');
    $primary = DeliveryCompany::factory()->create(['owner_user_id' => $primaryOwner->id]);
    DeliveryCompany::factory()->create(['owner_user_id' => $otherOwner->id]);

    $driver = DeliveryDriver::factory()->create(['company_id' => $primary->id]);
    $order = DeliveryOrder::factory()->create(['company_id' => $primary->id]);

    $driverPolicy = app(DeliveryDriverPolicy::class);
    $orderPolicy = app(DeliveryOrderPolicy::class);

    expect($driverPolicy->view($admin, $driver))->toBeTrue()
        ->and($driverPolicy->update($admin, $driver))->toBeTrue()
        ->and($orderPolicy->view($admin, $order))->toBeTrue()
        ->and($orderPolicy->update($admin, $order))->toBeTrue()
        ->and($driverPolicy->view($primaryOwner, $driver))->toBeTrue()
        ->and($orderPolicy->view($primaryOwner, $order))->toBeTrue()
        ->and($driverPolicy->view($otherOwner, $driver))->toBeFalse()
        ->and($orderPolicy->view($otherOwner, $order))->toBeFalse();
});
