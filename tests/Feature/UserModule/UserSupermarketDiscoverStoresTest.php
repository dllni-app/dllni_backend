<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\SmCategoryFactory;
use Database\Factories\SmOfferFactory;
use Database\Factories\SmProductFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Resturants\Models\Favorite;
use Modules\Supermarket\Models\SmStore;
use Modules\Supermarket\Models\SmStoreHours;

it('lists supermarket stores with pagination', function (): void {
    // Arrange
    SmStore::factory()->count(3)->create([
        'is_active' => true,
    ]);

    // Act
    $response = $this->getJson('/api/v1/user/supermarket/stores');

    // Assert
    $response->assertOk()->assertJsonStructure([
        'data',
        'links',
        'meta',
    ]);
});

it('filters supermarket stores by search query param', function (): void {
    config()->set('services.dallelni_search.auth_token', 'dallelni-ai');
    config()->set('services.dallelni_search.stores_base_url', 'https://dallelni.karriya.ai/sm-stores');

    // Arrange
    $matchingStore = SmStore::factory()->create([
        'name' => 'Super Noor Market',
        'is_active' => true,
        'suspension_until' => null,
    ]);

    SmStore::factory()->create([
        'name' => 'Another Store',
        'is_active' => true,
        'suspension_until' => null,
    ]);

    Http::fake([
        'https://dallelni.karriya.ai/sm-stores/search' => Http::response([
            'query' => 'noor',
            'results' => [
                [
                    'store_id' => $matchingStore->id,
                    'score' => 0.91,
                ],
            ],
        ]),
    ]);

    // Act
    $response = $this->getJson('/api/v1/user/supermarket/stores?search=noor');

    // Assert
    $response->assertOk();
    $names = collect($response->json('data'))->pluck('name')->all();
    expect($names)->toContain('Super Noor Market');
    expect($names)->not->toContain('Another Store');

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://dallelni.karriya.ai/sm-stores/search'
            && $request->hasHeader('auth-token', 'dallelni-ai')
            && ($request['query'] ?? null) === 'noor';
    });
});

it('returns distanceKm when sorting by nearest with coordinates', function (): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        expect(true)->toBeTrue();

        return;
    }

    // Arrange
    SmStore::factory()->create([
        'name' => 'Near You Store',
        'is_active' => true,
        'latitude' => 33.5138,
        'longitude' => 36.2765,
    ]);

    // Act
    $response = $this->getJson(
        '/api/v1/user/supermarket/stores?sort=nearest&latitude=33.5200&longitude=36.2900'
    );

    // Assert
    $response->assertOk();
    $row = collect($response->json('data'))->firstWhere('name', 'Near You Store');
    expect($row)->not->toBeNull();
    expect($row['distanceKm'])->toBeFloat()->toBeGreaterThan(0);
});

it('returns distanceKm when sorting by nearestBy with coordinates', function (): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        expect(true)->toBeTrue();

        return;
    }

    SmStore::factory()->create([
        'name' => 'Nearest By Store',
        'is_active' => true,
        'latitude' => 33.5138,
        'longitude' => 36.2765,
    ]);

    $response = $this->getJson(
        '/api/v1/user/supermarket/stores?sort=nearestBy&latitude=33.5200&longitude=36.2900'
    );

    $response->assertOk();
    $row = collect($response->json('data'))->firstWhere('name', 'Nearest By Store');
    expect($row)->not->toBeNull();
    expect($row['distanceKm'])->toBeFloat()->toBeGreaterThan(0);
});

it('sorts supermarket stores alphabetically by name', function (): void {
    SmStore::factory()->create([
        'name' => 'Zeta Store',
        'is_active' => true,
    ]);

    SmStore::factory()->create([
        'name' => 'Alpha Store',
        'is_active' => true,
    ]);

    $response = $this->getJson('/api/v1/user/supermarket/stores?sort=alphabet');

    $response->assertOk();
    $names = collect($response->json('data'))->pluck('name')->all();

    expect(array_search('Alpha Store', $names, true))->toBeLessThan(array_search('Zeta Store', $names, true));
});

it('filters supermarket stores by openNow', function (): void {
    CarbonImmutable::setTestNow('2026-06-15 14:00:00');

    try {
        // Arrange
        $openStore = SmStore::factory()->create([
            'name' => 'Open Store',
            'is_active' => true,
            'suspension_until' => null,
        ]);

        SmStoreHours::create([
            'store_id' => $openStore->id,
            'day_of_week' => mb_strtolower(now()->englishDayOfWeek),
            'open_time' => '08:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);

        $closedStore = SmStore::factory()->create([
            'name' => 'Closed Store',
            'is_active' => true,
            'suspension_until' => null,
        ]);

        SmStoreHours::create([
            'store_id' => $closedStore->id,
            'day_of_week' => mb_strtolower(now()->englishDayOfWeek),
            'open_time' => '00:00:00',
            'close_time' => '01:00:00',
            'is_closed' => false,
        ]);

        // Act
        $response = $this->getJson('/api/v1/user/supermarket/stores?filter[openNow]=1');

        // Assert
        $response->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();
        expect($names)->toContain('Open Store');
        expect($names)->not->toContain('Closed Store');
    } finally {
        CarbonImmutable::setTestNow();
    }
});


it('filters supermarket stores by featured flag', function (): void {
    $featured = SmStore::factory()->create([
        'name' => 'Featured Store',
        'is_active' => true,
        'is_featured' => true,
        'suspension_until' => null,
    ]);

    $regular = SmStore::factory()->create([
        'name' => 'Regular Store',
        'is_active' => true,
        'is_featured' => false,
        'suspension_until' => null,
    ]);

    $response = $this->getJson('/api/v1/user/supermarket/stores?filter[isFeatured]=1');

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain($featured->id);
    expect($ids)->not->toContain($regular->id);
});

it('filters supermarket stores by minimum average rating', function (): void {
    $highRated = SmStore::factory()->create([
        'name' => 'High Rated Store',
        'is_active' => true,
        'average_rating' => 4.5,
        'suspension_until' => null,
    ]);

    $lowRated = SmStore::factory()->create([
        'name' => 'Low Rated Store',
        'is_active' => true,
        'average_rating' => 3.5,
        'suspension_until' => null,
    ]);

    $response = $this->getJson('/api/v1/user/supermarket/stores?filter[averageRatingMin]=4');

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain($highRated->id);
    expect($ids)->not->toContain($lowRated->id);
});

it('accepts the browse filters together', function (): void {
    CarbonImmutable::setTestNow('2026-06-15 14:00:00');

    try {
        $matching = SmStore::factory()->create([
            'name' => 'Matching Filter Store',
            'is_active' => true,
            'is_featured' => true,
            'average_rating' => 4.8,
            'suspension_until' => null,
        ]);

        SmStoreHours::create([
            'store_id' => $matching->id,
            'day_of_week' => mb_strtolower(now()->englishDayOfWeek),
            'open_time' => '08:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);

        SmStore::factory()->create([
            'name' => 'Non Matching Filter Store',
            'is_active' => true,
            'is_featured' => false,
            'average_rating' => 3.0,
            'suspension_until' => null,
        ]);

        $response = $this->getJson(
            '/api/v1/user/supermarket/stores?filter[openNow]=1&filter[isFeatured]=1&filter[averageRatingMin]=4'
        );

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        expect($ids)->toContain($matching->id);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('includes isFavorited and highestOfferDiscountValue in store browse response', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $store = SmStore::factory()->create([
        'name' => 'Favorited Store',
        'is_active' => true,
    ]);

    Favorite::create([
        'user_id' => $user->id,
        'favorable_type' => SmStore::class,
        'favorable_id' => $store->id,
    ]);

    SmOfferFactory::new()->create([
        'store_id' => $store->id,
        'is_active' => true,
        'discount_value' => 5,
        'ends_at' => now()->addDay(),
    ]);

    SmOfferFactory::new()->create([
        'store_id' => $store->id,
        'is_active' => true,
        'discount_value' => 25,
        'ends_at' => now()->addDay(),
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$user->createToken('test')->plainTextToken}")
        ->getJson('/api/v1/user/supermarket/stores');

    $response->assertOk();
    $row = collect($response->json('data'))->firstWhere('id', $store->id);

    expect($row)->not->toBeNull();
    expect($row['isFavorited'])->toBeTrue();
    expect((float) $row['highestOfferDiscountValue'])->toBe(25.0);
});

it('shows a supermarket store by id', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $store = SmStore::factory()->create([
        'name' => 'Detail Store',
        'is_active' => true,
    ]);

    Favorite::create([
        'user_id' => $user->id,
        'favorable_type' => SmStore::class,
        'favorable_id' => $store->id,
    ]);

    $offer = SmOfferFactory::new()->create([
        'store_id' => $store->id,
        'is_active' => true,
        'discount_value' => 30,
        'ends_at' => now()->addDay(),
    ]);

    $category = SmCategoryFactory::new()->create(['store_id' => $store->id]);
    $product = SmProductFactory::new()->create([
        'store_id' => $store->id,
        'category_id' => $category->id,
        'name' => 'Detail Product',
        'is_available' => true,
    ]);

    Favorite::create([
        'user_id' => $user->id,
        'favorable_type' => $product->getMorphClass(),
        'favorable_id' => $product->id,
    ]);

    $response = $this->getJson("/api/v1/user/supermarket/stores/{$store->id}");

    $response->assertOk()
        ->assertJsonPath('store.id', $store->id)
        ->assertJsonPath('store.name', 'Detail Store')
        ->assertJsonPath('store.isFavorited', true)
        ->assertJsonPath('store.highestOffer.id', $offer->id)
        ->assertJsonStructure([
            'store' => [
                'storeHours',
                'categories',
                'products',
                'offers',
                'coupons',
                'isOpenNow',
            ],
        ]);

    // The customer resource intentionally excludes merchant-only relations.
    foreach (['owner', 'ownerUserId', 'orders', 'documents', 'trustLogs', 'dailyStats', 'commissionRules', 'assistantQueries', 'recurringOrders', 'staff'] as $privateField) {
        $response->assertJsonMissingPath('store.'.$privateField);
    }

    expect((float) $response->json('store.highestOfferDiscountValue'))->toBe(30.0);

    $productRow = collect($response->json('store.products'))->firstWhere('id', $product->id);
    expect($productRow)->not->toBeNull();
    expect($productRow['isFavorite'])->toBeTrue();
});

it('does not show inactive supermarket stores', function (): void {
    $store = SmStore::factory()->create([
        'is_active' => false,
    ]);

    $this->getJson("/api/v1/user/supermarket/stores/{$store->id}")->assertNotFound();
});
