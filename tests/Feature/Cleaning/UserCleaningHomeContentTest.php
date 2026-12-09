<?php

declare(strict_types=1);

use Modules\Cleaning\Models\CleaningBanner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\User\Http\Resources\UserCleaningHomeTypeResource;
use Modules\Cleaning\Services\CleaningBookingPresentation;

it('returns public cleaning home content with active types ordered by section sort order', function (): void {
    CleaningHomeType::query()->forceDelete();
    CleaningEventType::query()->update(['is_active' => false]);
    CleaningBanner::query()->delete();

    CleaningBanner::factory()->create([
        'title' => 'Cleaning banner',
        'sort_order' => 1,
        'starts_at' => now()->subMinute(),
        'ends_at' => now()->addDay(),
        'is_active' => true,
    ]);

    $propertySecond = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY,
        'code' => 'office_premium',
        'booking_value' => 'office',
        'title' => 'مكتب فاخر',
        'external_image_url' => 'https://example.com/office.jpg',
        'sort_order' => 20,
        'is_active' => true,
    ]);

    $propertyFirst = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY,
        'code' => 'small_apartment',
        'booking_value' => 'apartment',
        'title' => 'شقة صغيرة',
        'description' => 'تنظيف الشقق الصغيرة',
        'icon_key' => 'apartment',
        'external_image_url' => 'https://example.com/apartment.jpg',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY,
        'code' => 'hidden_villa',
        'booking_value' => 'villa',
        'title' => 'فيلا مخفية',
        'external_image_url' => 'https://example.com/villa.jpg',
        'sort_order' => 1,
        'is_active' => false,
    ]);

    CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY,
        'code' => 'unsupported_property',
        'booking_value' => 'unsupported_property',
        'title' => 'غير مدعوم',
        'is_active' => true,
    ]);

    $occasion = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_OCCASION,
        'code' => 'graduation_party',
        'booking_value' => 'birthday',
        'title' => 'حفلة تخرج',
        'external_image_url' => 'https://example.com/graduation.jpg',
        'sort_order' => 5,
        'is_active' => true,
    ]);

    $event = CleaningEventType::query()->where('slug', 'birthday')->firstOrFail();
    $event->update(['is_active' => true, 'name' => 'Birthday event', 'icon_key' => 'birthday', 'sort_order' => 5]);
    $this->getJson('/api/v1/user/cleaning/home/content')
        ->assertOk()
        ->assertJsonCount(1, 'banners')
        ->assertJsonCount(2, 'propertyTypes')
        ->assertJsonCount(1, 'occasionTypes')
        ->assertJsonPath('propertyTypes.0.id', $propertyFirst->id)
        ->assertJsonPath('propertyTypes.0.code', 'small_apartment')
        ->assertJsonPath('propertyTypes.0.value', 'apartment')
        ->assertJsonPath('propertyTypes.0.description', 'تنظيف الشقق الصغيرة')
        ->assertJsonPath('propertyTypes.0.iconKey', 'apartment')
        ->assertJsonMissingPath('propertyTypes.0.imageUrl')
        ->assertJsonMissingPath('propertyTypes.0.contentCode')
        ->assertJsonPath('propertyTypes.0.iconUrl', asset('images/cleaning-catalog-icons/apartment_outlined.svg'))
        ->assertJsonPath('propertyTypes.1.id', $propertySecond->id)
        ->assertJsonPath('occasionTypes.0.id', $event->id)
        ->assertJsonPath('occasionTypes.0.code', 'birthday_party')
        ->assertJsonMissingPath('occasionTypes.0.contentCode')
        ->assertJsonPath('occasionTypes.0.title', 'Birthday event')
        ->assertJsonPath('occasionTypes.0.value', 'birthday');
});

it('uses one authoritative event definition for visibility, icon and order', function (): void {
    $event = CleaningEventType::query()->where('slug', 'large_gathering')->firstOrFail();
    $event->update(['name' => 'Updated event', 'icon_key' => 'birthday', 'sort_order' => 1, 'is_active' => true]);
    $event->fields()->create(['label' => 'Guest count', 'field_type' => 'number', 'is_required' => true, 'sort_order' => 1, 'is_active' => true]);
    $this->getJson('/api/v1/user/cleaning/home/content')->assertOk()
        ->assertJsonPath('occasionTypes.0.eventTypeId', $event->id)
        ->assertJsonPath('occasionTypes.0.title', 'Updated event')
        ->assertJsonPath('occasionTypes.0.value', 'large_gathering')
        ->assertJsonPath('occasionTypes.0.iconUrl', asset('images/cleaning-catalog-icons/cake_outlined.svg'))
        ->assertJsonMissingPath('occasionTypes.0.imageUrl')
        ->assertJsonPath('occasionTypes.0.fields.0.label', 'Guest count');
    $event->update(['is_active' => false]);
    expect(collect($this->getJson('/api/v1/user/cleaning/home/content')->assertOk()->json('occasionTypes'))->pluck('value'))->not->toContain('large_gathering');
});

it('never uses an obsolete occasion card as a property source or customer occasion', function (): void {
    $card = CleaningHomeType::query()->create([
        'section' => 'occasion',
        'code' => 'retired_occasion',
        'booking_value' => 'funeral',
        'title' => 'Retired card',
        'is_active' => true,
    ]);
    CleaningEventType::query()->where('slug', 'funeral')->update(['is_active' => false]);

    expect(collect($this->getJson('/api/v1/user/cleaning/home/content')->assertOk()->json('occasionTypes'))->pluck('title'))
        ->not->toContain('Retired card');
    expect(fn () => app(\Modules\Cleaning\Services\CleaningV3CatalogDraftValidator::class)->assertActiveSource('property', $card->id))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});


it('serializes cleaning home types even if optional display attributes are missing', function (): void {
    $type = (new CleaningHomeType())->newFromBuilder([
        'id' => 999,
        'section' => CleaningHomeType::SECTION_PROPERTY,
        'code' => 'apartment',
        'booking_value' => 'apartment',
        'title' => 'شقة',
        'image_path' => null,
        'external_image_url' => null,
        'sort_order' => 1,
    ]);

    $wasStrict = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes(true);

    try {
        $response = (new UserCleaningHomeTypeResource($type))->toArray(Request::create('/'));

        expect($response['description'])->toBeNull()
            ->and($response['iconKey'])->toBe('apartment')
            ->and($response['value'])->toBe('apartment')
            ->and($response)->not->toHaveKey('imageUrl');
    } finally {
        Model::preventAccessingMissingAttributes($wasStrict);
    }
});

it('serves editable landing copy without inventing an hourly service', function (): void {
    config()->set('cleaning_v3_catalog.read_enabled', false);
    $texts = CleaningBookingPresentation::texts();
    $texts['landing_property_hint'] = 'اختر المكان المناسب لك.';
    CleaningBookingPresentation::update($texts);

    $this->getJson('/api/v1/user/cleaning/home/content')
        ->assertOk()
        ->assertJsonPath('presentation.landing_property_hint', 'اختر المكان المناسب لك.')
        ->assertJsonPath('hourlyService', null)
        ->assertJsonMissingPath('presentation.payment_hint');
});
