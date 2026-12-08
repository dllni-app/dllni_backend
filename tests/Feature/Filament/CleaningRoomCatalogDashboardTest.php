<?php

declare(strict_types=1);

use App\Filament\Pages\FinancialSettings;
use App\Filament\Resources\CleaningRoomTypes\CleaningRoomTypeResource;
use App\Filament\Resources\CleaningRoomTypes\Pages\CreateCleaningRoomType;
use App\Filament\Resources\CleaningRoomTypes\Pages\EditCleaningRoomType;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\User\Services\UserCleaningOrderEstimationService;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    app()->setLocale('ar');
    $role = Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole($role);
    $this->actingAs($admin);
});

it('renders the Arabic room catalog list/create/edit using existing Filament design', function (): void {
    $room = CleaningRoomType::query()->firstOrFail();

    $this->get(CleaningRoomTypeResource::getUrl('index', panel: 'admin'))
        ->assertSuccessful();
    $this->get(CleaningRoomTypeResource::getUrl('create', panel: 'admin'))
        ->assertSuccessful();
    $this->get(CleaningRoomTypeResource::getUrl('edit', ['record' => $room], panel: 'admin'))
        ->assertSuccessful();
});

it('creates a new room with independently managed hourly rates and suggested minutes', function (): void {
    Livewire::test(CreateCleaningRoomType::class)
        ->fillForm([
            'regular_description' => 'Surface cleaning and dust removal.',
            'deep_description' => 'Detailed cleaning behind movable items.',
            'name' => 'غرفة خدمات إضافية',
            'icon_key' => 'home',
            'regular_hourly_rate' => 150,
            'deep_hourly_rate' => 315,
            'is_active' => true,
            'suggested_minutes_by_size' => [
                'small' => ['regular' => 25, 'deep' => 50],
                'medium' => ['regular' => 45, 'deep' => 90],
                'large' => ['regular' => 60, 'deep' => 120],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $room = CleaningRoomType::query()->latest('id')->firstOrFail();
    expect((float) $room->regular_hourly_rate)->toBe(150.0)
        ->and((float) $room->deep_hourly_rate)->toBe(315.0)
        ->and(data_get($room->suggested_minutes_by_size, 'large.deep'))->toBe(120);
});

it('generates stable internal room codes without displaying them or accepting manual order', function (): void {
    $form = Livewire::test(CreateCleaningRoomType::class)
        ->assertFormFieldDoesNotExist('code')
        ->assertFormFieldDoesNotExist('sort_order');
    $form->fillForm([
        'name' => 'QA generated room',
        'icon_key' => 'office',
        'regular_description' => 'Surface cleaning.',
        'deep_description' => 'Detailed cleaning.',
        'regular_hourly_rate' => 100,
        'deep_hourly_rate' => 200,
        'suggested_minutes_by_size' => [
            'small' => ['regular' => 20, 'deep' => 40],
            'medium' => ['regular' => 30, 'deep' => 60],
            'large' => ['regular' => 40, 'deep' => 80],
        ],
    ])->call('create')->assertHasNoFormErrors();
    $room = CleaningRoomType::query()->where('name', 'QA generated room')->firstOrFail();
    expect($room->code)->toMatch('/^[a-z][a-z0-9_-]{0,63}$/D');
    $code = $room->code;
    Livewire::test(EditCleaningRoomType::class, ['record' => $room->id])
        ->assertFormFieldDoesNotExist('code')
        ->fillForm(['name' => 'Renamed room'])->call('save')->assertHasNoFormErrors();
    expect($room->fresh()->code)->toBe($code);
});


it('persists the supervisor hourly rate from the existing settings page', function (): void {
    Livewire::test(FinancialSettings::class)
        ->set('supervisorHourlyRate', 430.50)
        ->call('save')
        ->assertHasNoErrors();

    expect((float) App\Models\CleaningFinancialSetting::query()->latest('id')->value('supervisor_hourly_rate'))
        ->toBe(430.50);
});

it('edits hourly rates and hides an archived type without changing its canonical identity', function (): void {
    $room = CleaningRoomType::query()->create([
        'code' => 'qa_editable_annex',
        'regular_description' => 'Surface cleaning and dust removal.',
        'deep_description' => 'Detailed cleaning behind movable items.',
        'name' => 'غرفة خدمات',
        'icon_key' => 'warehouse',
        'regular_hourly_rate' => 150,
        'deep_hourly_rate' => 315,
        'suggested_minutes_by_size' => [
            'small' => ['regular' => 25, 'deep' => 50],
            'medium' => ['regular' => 45, 'deep' => 90],
            'large' => ['regular' => 60, 'deep' => 120],
        ],
        'sort_order' => 30,
        'is_active' => true,
    ]);

    Livewire::test(EditCleaningRoomType::class, ['record' => $room->getKey()])
        ->assertFormFieldDoesNotExist('code')
        ->fillForm([
            'name' => 'غرفة خدمات محدثة',
            'regular_hourly_rate' => 210,
            'deep_hourly_rate' => 420,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $room->refresh();
    expect($room->code)->toBe('qa_editable_annex')
        ->and($room->name)->toBe('غرفة خدمات محدثة')
        ->and((float) $room->regular_hourly_rate)->toBe(210.0)
        ->and((float) $room->deep_hourly_rate)->toBe(420.0)
        ->and($room->is_active)->toBeTrue();

    $catalog = $this->getJson('/api/v1/user/cleaning/room-types')->assertOk();
    $published = collect($catalog->json('data'))->firstWhere('code', 'qa_editable_annex');
    expect($published)->not->toBeNull()
        ->and($published['name'])->toBe('غرفة خدمات محدثة')
        ->and((float) $published['regularHourlyRate'])->toBe(210.0)
        ->and((float) $published['deepHourlyRate'])->toBe(420.0);

    $priced = app(UserCleaningOrderEstimationService::class)->price('apartment', [
        'room_size_breakdown' => ['qa_editable_annex' => ['small' => 1]],
        'room_estimated_hours' => ['qa_editable_annex.small.1' => 1],
    ], null, null);
    expect((float) $priced['basePrice'])->toBe(210.0);

    Livewire::test(EditCleaningRoomType::class, ['record' => $room->getKey()])
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $room->refresh();
    expect($room->code)->toBe('qa_editable_annex')
        ->and($room->is_active)->toBeFalse()
        ->and(CleaningRoomType::availableCodes())->not->toContain('qa_editable_annex');

    $archivedCatalog = $this->getJson('/api/v1/user/cleaning/room-types')->assertOk();
    expect(collect($archivedCatalog->json('data'))->pluck('code'))->not->toContain('qa_editable_annex');
});

it('denies unauthorised users room catalog pricing management', function (): void {
    $room = CleaningRoomType::query()->firstOrFail();
    $this->actingAs(User::factory()->create());

    expect(CleaningRoomTypeResource::canViewAny())->toBeFalse()
        ->and(CleaningRoomTypeResource::canCreate())->toBeFalse()
        ->and(CleaningRoomTypeResource::canEdit($room))->toBeFalse()
        ->and(CleaningRoomTypeResource::canDelete($room))->toBeFalse();
});

it('permits deleting never-used room types but protects those referenced by bookings', function (): void {
    $room = CleaningRoomType::query()->create([
        'code' => 'qa_supply_room',
        'name' => 'غرفة تخزين مؤقتة',
        'icon_key' => 'warehouse',
        'regular_hourly_rate' => 100,
        'deep_hourly_rate' => 200,
        'suggested_minutes_by_size' => [
            'small' => ['regular' => 30, 'deep' => 60],
            'medium' => ['regular' => 40, 'deep' => 80],
            'large' => ['regular' => 50, 'deep' => 100],
        ],
        'sort_order' => 99,
        'is_active' => true,
    ]);

    expect(CleaningRoomTypeResource::canDelete($room))->toBeTrue();

    \Tests\Support\HistoricalCleaningBookingFixture::create([
        'property_details' => [
            'room_size_breakdown' => [
                'qa_supply_room' => ['small' => 1, 'medium' => 0, 'large' => 0],
            ],
        ],
    ]);

    expect(CleaningRoomTypeResource::canDelete($room))->toBeFalse();
});
