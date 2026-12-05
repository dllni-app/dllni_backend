<?php
declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Models\User;
use Database\Factories\SmStoreFactory;
use Laravel\Sanctum\Sanctum;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Models\RestaurantStaff;
use Modules\Supermarket\Models\SmStoreStaff;
use Spatie\Permission\Models\Permission;

$matrix = [
    'restaurant' => [
        'ro.menu' => '/api/v1/restaurant-owner/products',
        'ro.offers_coupons' => '/api/v1/restaurant-owner/offers',
        'ro.orders' => '/api/v1/restaurant-owner/orders',
        'ro.staff_register' => '/api/v1/restaurant-owner/employees',
        'ro.store_hours' => '/api/v1/restaurant-owner/restaurant/operating-hours',
        'ro.warehouse' => '/api/v1/restaurant-owner/inventory-summary',
    ],
    'supermarket' => [
        'so.products' => '/api/v1/store-owner/products',
        'so.offers_coupons' => '/api/v1/sm-offers',
        'so.orders' => '/api/v1/sm-orders',
        'so.staff_register' => '/api/v1/store-owner/employees',
        'so.store_hours' => '/api/v1/store-owner/store/operating-hours',
        'so.warehouse' => '/api/v1/store-owner/inventory/summary',
    ],
];

foreach ($matrix as $section => $routes) {
    foreach ($routes as $allowed => $endpoint) {
        it("isolates and revokes $allowed", function () use ($section, $routes, $allowed): void {
            $type = $section === 'restaurant' ? UserModuleType::RestaurantSeller : UserModuleType::SupermarketSeller;
            $owner = User::factory()->create(['module_type' => $type->value]);
            $employee = User::factory()->create(['module_type' => $type->value]);
            if ($section === 'restaurant') {
                $merchant = Restaurant::factory()->create(['user_id' => $owner->id]);
                RestaurantStaff::query()->create(['restaurant_id' => $merchant->id, 'user_id' => $employee->id, 'is_active' => true]);
            } else {
                $merchant = SmStoreFactory::new()->create(['owner_user_id' => $owner->id]);
                SmStoreStaff::query()->create(['store_id' => $merchant->id, 'user_id' => $employee->id, 'is_active' => true]);
            }
            foreach (array_keys($routes) as $name) {
                Permission::findOrCreate($name, 'web');
            }
            $employee->syncPermissions([$allowed]);
            Sanctum::actingAs($employee->fresh());
            foreach ($routes as $name => $route) {
                $response = $this->getJson($route);
                if ($name === $allowed) {
                    $response->assertOk();
                } else {
                    $response->assertForbidden();
                }
            }
            $employee->syncPermissions([]);
            Sanctum::actingAs($employee->fresh());
            foreach ($routes as $route) {
                $this->getJson($route)->assertForbidden();
            }
            Sanctum::actingAs($owner->fresh());
            foreach ($routes as $route) {
                $this->getJson($route)->assertOk();
            }
        });
    }
}
