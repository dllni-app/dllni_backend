<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Models\User;
use Database\Factories\SmOrderFactory;
use Database\Factories\SmStoreFactory;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Restaurant;

it('accepts a single verified completed-order review and scopes owner feed', function (string $section): void {
    $restaurant = $section === 'restaurant';
    $owner = User::factory()->create(['module_type' => $restaurant ? UserModuleType::RestaurantSeller->value : UserModuleType::SupermarketSeller->value]);
    $customer = User::factory()->create();
    $other = User::factory()->create();
    $merchant = $restaurant ? Restaurant::factory()->create(['user_id' => $owner->id]) : SmStoreFactory::new()->create(['owner_user_id' => $owner->id]);
    $otherMerchant = $restaurant ? Restaurant::factory()->create() : SmStoreFactory::new()->create();
    $makeOrder = fn ($user, $shop, $status) => $restaurant
        ? Order::factory()->create(['user_id' => $user->id, 'restaurant_id' => $shop->id, 'status' => $status])
        : SmOrderFactory::new()->create(['customer_id' => $user->id, 'store_id' => $shop->id, 'status' => $status]);
    $order = $makeOrder($customer, $merchant, 'completed');
    $second = $makeOrder($customer, $merchant, 'completed');
    $pending = $makeOrder($customer, $merchant, 'pending');
    $cancelled = $makeOrder($customer, $merchant, 'cancelled');
    $foreign = $makeOrder($other, $otherMerchant, 'completed');
    $url = fn ($o) => "/api/v1/user/orders/$section/{$o->id}/review";

    Sanctum::actingAs($customer);
    $this->getJson($url($order))->assertOk()->assertJsonPath('data.canReview', true);
    $this->postJson($url($foreign), ['rating' => 5])->assertNotFound();
    $this->postJson($url($pending), ['rating' => 5])->assertConflict();
    $this->postJson($url($cancelled), ['rating' => 5])->assertConflict();
    $this->postJson($url($order), ['rating' => 6])->assertUnprocessable();
    $this->postJson($url($order), ['rating' => 4, 'comment' => 'ممتاز'])->assertCreated()->assertJsonPath('data.review.rating', 4);
    $this->postJson($url($order), ['rating' => 1])->assertOk()->assertJsonPath('data.review.rating', 4);
    $this->getJson($url($order))->assertOk()->assertJsonPath('data.canReview', false);
    $this->postJson($url($second), ['rating' => 2])->assertCreated();
    expect((int) $merchant->fresh()->total_reviews)->toBe(2);
    expect((float) $merchant->fresh()->average_rating)->toBe(3.0);
    $table = $restaurant ? 'reviews' : 'sm_reviews';
    expect(DB::table($table)->where('order_id', $order->id)->count())->toBe(1);

    Sanctum::actingAs($other);
    $this->postJson($url($foreign), ['rating' => 5])->assertCreated();
    $feed = $restaurant ? '/api/v1/restaurant-owner/reviews' : '/api/v1/store-owner/reviews';
    $this->getJson($feed)->assertForbidden();
    Sanctum::actingAs($owner);
    $this->postJson($url($order), ['rating' => 5])->assertForbidden();
    $response = $this->getJson($feed)->assertOk()->assertJsonPath('summary.total', 2)->assertJsonCount(2, 'data');
    expect(collect($response->json('data'))->pluck('orderId')->all())->not->toContain($foreign->id);
    $this->getJson($feed.'?rating=4&perPage=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.orderId', $order->id);
    $this->getJson($feed.'?perPage=51')->assertUnprocessable();
    if ($restaurant) {
        $this->getJson('/api/v1/reviews')->assertOk()->assertJsonCount(2, 'data');
        $foreignReview = DB::table('reviews')->where('order_id', $foreign->id)->value('id');
        $this->getJson('/api/v1/reviews/'.$foreignReview)->assertForbidden();
        $this->getJson('/api/v1/reviews?filter[restaurantId]='.$otherMerchant->id)->assertOk()->assertJsonCount(0, 'data');
    }
})->with(['restaurant', 'supermarket']);
