<?php

declare(strict_types=1);

use Database\Factories\CategoryFactory;
use Database\Factories\ProductFactory;
use Illuminate\Support\Facades\Http;
use Modules\Resturants\Models\FoodDiscoveryCategory;
use Modules\Resturants\Models\Restaurant;

it('defaults the restaurant catalog to Arabic and honors an explicit English request', function (): void {
    config(['restaurant_v2.enabled' => true, 'meilisearch_catalog.enabled' => false]);
    Http::fake();
    app()->setLocale('en');

    $arabic = "\u{0634}\u{0627}\u{0648}\u{0631}\u{0645}\u{0627}";
    $family = FoodDiscoveryCategory::query()->create([
        'slug' => 'test-localized-shawarma',
        'name_ar' => $arabic,
        'name_en' => 'Shawarma',
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $restaurant = Restaurant::factory()->create(['is_active' => true, 'suspension_until' => null]);
    $menu = CategoryFactory::new()->create(['restaurant_id' => $restaurant->id, 'is_active' => true]);
    ProductFactory::new()->create([
        'restaurant_id' => $restaurant->id,
        'category_id' => $menu->id,
        'name' => 'QA locale dish',
        'is_available' => true,
        'catalog_role' => 'independent',
        'classification_status' => 'reviewed',
        'product_kind' => 'main_dish',
        'primary_food_category_id' => $family->id,
    ]);

    $path = '/api/v2/user/restaurants/food-categories';
    $this->getJson($path, ['Accept-Language' => ''])->assertOk()->assertJsonPath('data.0.name', $arabic)
        ->assertHeader('Content-Language', 'ar')
        ->assertHeader('Vary', 'Accept-Language');
    $this->getJson('/api/v2/user/restaurants/home/food-categories', ['Accept-Language' => ''])
        ->assertOk()->assertJsonPath('data.items.0.name', $arabic);
    $this->getJson($path, ['Accept-Language' => 'en-US,en;q=0.9'])
        ->assertOk()->assertJsonPath('data.0.name', 'Shawarma')
        ->assertHeader('Content-Language', 'en');
    $this->getJson($path, ['Accept-Language' => 'fr-FR'])
        ->assertOk()->assertJsonPath('data.0.name', $arabic);
    expect(app()->getLocale())->toBe('en');
    Http::assertNothingSent();
});
