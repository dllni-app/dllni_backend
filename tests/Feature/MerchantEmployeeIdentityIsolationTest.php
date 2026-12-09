<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Models\User;
use Database\Factories\SmStoreFactory;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Resturants\Models\Restaurant;

foreach (['restaurant', 'supermarket'] as $section) {
    foreach (['email', 'legacy_phone'] as $collision) {
        it("rejects existing identity on $section employee creation ($collision)", function () use ($section, $collision): void {
            $owner = User::factory()->create(['module_type' => $section === 'restaurant'
                ? UserModuleType::RestaurantSeller->value : UserModuleType::SupermarketSeller->value]);
            if ($section === 'restaurant') {
                Restaurant::factory()->create(['user_id' => $owner->id]);
            } else {
                SmStoreFactory::new()->create(['owner_user_id' => $owner->id]);
            }
            $existing = User::factory()->create([
                'name' => 'Existing fixture',
                'email' => 'identity.fixture@example.com',
                'phone' => '0944000971',
                'module_type' => null,
            ]);
            $snapshot = $existing->fresh()->getRawOriginal();
            $count = User::query()->count();
            Sanctum::actingAs($owner);
            $route = $section === 'restaurant' ? '/api/v1/restaurant-owner/employees' : '/api/v1/store-owner/employees';
            $body = [
                'name' => 'New isolated employee',
                'email' => $collision === 'email' ? $existing->email : 'fresh.fixture@example.com',
                'phone' => $collision === 'legacy_phone' ? '+963944000971' : '+963944000972',
                'isActive' => true,
            ];
            if ($section === 'restaurant') {
                $body['password'] = 'TemporaryIsolatedFixture42!';
            }
            $this->postJson($route, $body)->assertUnprocessable();
            expect($existing->fresh()->getRawOriginal() === $snapshot)->toBeTrue();
            expect(User::query()->count())->toBe($count);
            expect(DB::table($section === 'restaurant' ? 'restaurant_staff' : 'sm_store_staff')
                ->where('user_id', $existing->id)->exists())->toBeFalse();
        });
    }
}