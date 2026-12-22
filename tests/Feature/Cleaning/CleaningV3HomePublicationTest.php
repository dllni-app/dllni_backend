<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cleaning\Models\CleaningBanner;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('shows only published V3 properties and banners for the selected audience', function (): void {
    config()->set([
        'cleaning_v3_catalog.admin_publication_enabled' => true,
        'cleaning_v3_catalog.read_enabled' => true,
    ]);
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);

    $property = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY, 'code' => 'v3_visible',
        'booking_value' => 'v3_visible', 'title' => 'عقار منشور', 'is_active' => true,
    ]);
    CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY, 'code' => 'legacy_only',
        'booking_value' => 'legacy_only', 'title' => 'عقار قديم', 'is_active' => true,
    ]);
    $draft = CleaningV3CatalogVersion::query()->create(['title' => 'V3 home test']);
    $item = $draft->items()->create([
        'item_key' => 'test.property', 'source_type' => 'property', 'source_id' => $property->id,
        'label_ar' => 'عقار منشور', 'measurement_mode' => 'count', 'required' => true,
        'input_rules' => ['min' => 1, 'max' => 5, 'step' => 1],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $item->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
            'quantity_min' => '1', 'quantity_max' => '6', 'unit_price' => '100000.00',
            'unit_effort_minutes' => '30.00', 'is_enabled' => true,
        ]);
    }
    foreach (['cleaning', 'occasion', 'all'] as $audience) {
        CleaningBanner::query()->create([
            'title' => $audience, 'image_path' => $audience.'.jpg',
            'audience' => $audience, 'is_active' => true,
        ]);
    }

    $this->getJson('/api/v1/user/cleaning/home/content')->assertStatus(503);
    $hash = app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft);
    app(CleaningV3AdminCatalogPublication::class)->publish($draft, $hash);

    $response = $this->getJson('/api/v1/user/cleaning/home/content')->assertOk()
        ->assertJsonPath('catalogRevision', $hash)
        ->assertJsonCount(1, 'propertyTypes')
        ->assertJsonPath('propertyTypes.0.id', $property->id)
        ->assertJsonCount(2, 'banners')
        ->assertJsonCount(2, 'occasionBanners');
    expect(collect($response->json('banners'))->pluck('title')->all())->toEqualCanonicalizing(['cleaning', 'all'])
        ->and(collect($response->json('occasionBanners'))->pluck('title')->all())->toEqualCanonicalizing(['occasion', 'all']);
});
it('exposes V3 category and dirt labels without exposing pricing rules', function (): void {
    $property = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY, 'code' => 'v3_labels',
        'booking_value' => 'v3_labels', 'title' => 'منزل', 'is_active' => true,
    ]);
    $level = \Modules\Cleaning\Models\CleaningDirtinessLevel::query()->create([
        'name' => 'مغبر', 'slug' => 'dusty', 'price_multiplier' => 1.2, 'is_active' => true,
    ]);
    $category = \Modules\Cleaning\Models\CleaningSpecialServiceCategory::query()->create([
        'name' => 'إضافات', 'slug' => 'extras', 'is_active' => true,
    ]);
    $service = \Modules\Cleaning\Models\CleaningSpecialService::query()->create([
        'name' => 'تنظيف إضافي', 'pricing_unit' => 'piece', 'base_unit_price' => 1000,
        'cleaning_special_service_category_id' => $category->id, 'is_active' => true,
    ]);
    $draft = CleaningV3CatalogVersion::query()->create(['title' => 'Labels']);
    $draft->items()->create([
        'item_key' => 'labels.property', 'source_type' => 'property', 'source_id' => $property->id,
        'label_ar' => 'منزل', 'measurement_mode' => 'fixed',
        'input_rules' => ['propertyAreaPricing' => ['dirt' => ['dusty' => '20.00']]],
    ]);
    $draft->items()->create([
        'item_key' => 'labels.extra', 'source_type' => 'special_service', 'source_id' => $service->id,
        'label_ar' => 'تنظيف إضافي', 'measurement_mode' => 'fixed', 'input_rules' => [],
    ]);
    $serializer = app(\Modules\Cleaning\Services\CleaningV3CatalogPublicSerializer::class);
    $items = collect($serializer->serialize($draft->fresh(), 'ar')['items'])->keyBy('key');
    expect($items['labels.property']['roomDirtLevelLabels'])->toBe(['dusty' => 'مغبر'])
        ->and($items['labels.extra']['categoryKey'])->toBe('extras')
        ->and($items['labels.extra']['categoryLabel'])->toBe('إضافات')
        ->and($items['labels.property'])->not->toHaveKey('propertyAreaPricing');
    $level->update(['name' => 'مترب']);
    $service->update(['name' => 'تنظيف النوافذ']);
    $items = collect($serializer->serialize($draft->fresh(), 'ar')['items'])->keyBy('key');
    expect($items['labels.property']['roomDirtLevelLabels']['dusty'])->toBe('مترب')
        ->and($items['labels.extra']['label'])->toBe('تنظيف النوافذ');
});
