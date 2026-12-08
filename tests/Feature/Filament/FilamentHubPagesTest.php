<?php

declare(strict_types=1);

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\SystemAlertStatus;
use App\Filament\Pages\CleaningOverview;
use App\Filament\Pages\RestaurantSectionHub;
use App\Filament\Pages\SupermarketSectionHub;
use App\Filament\Pages\SupermarketStatsPage;
use App\Filament\Resources\CleaningNeighborhoods\CleaningNeighborhoodResource;
use App\Filament\Resources\CleaningNeighborhoods\Pages\CreateCleaningNeighborhood;
use App\Filament\Resources\CleaningNeighborhoods\Pages\EditCleaningNeighborhood;
use App\Filament\Resources\MasterProducts\MasterProductResource;
use App\Filament\Resources\SmCategories\SmCategoryResource;
use App\Filament\Resources\SmOrderDisputes\SmOrderDisputeResource;
use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Filament\Resources\SmStores\SmStoreResource;
use App\Models\SystemAlert;
use App\Models\User;
use Database\Factories\OrderFactory;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningNeighborhood;
use Modules\Resturants\Models\Order;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $guardName = (string) config('auth.defaults.guard', 'web');
    Role::findOrCreate('admin', $guardName);

    $adminUser = User::factory()->create([
        'email' => 'hub-pages-test@example.com',
    ]);
    $adminUser->assignRole('admin');

    expect($adminUser->fresh()->hasRole('admin', $guardName))->toBeTrue();

    $this->actingAs($adminUser);
});

it('allows an admin to load the supermarket section hub', function (): void {
    $this->get(SupermarketSectionHub::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('نظرة عامة (السوبرماركت)');

    $metrics = Livewire::test(SupermarketSectionHub::class)->instance()->getViewData()['overviewKpis'];
    expect(array_column($metrics, 'icon'))->toBe([
        'heroicon-o-building-storefront',
        'heroicon-o-shopping-cart',
        'heroicon-o-eye',
    ]);
});

it('allows an admin to load the supermarket statistics page', function (): void {
    $this->get(SupermarketStatsPage::getUrl([], isAbsolute: false))
        ->assertSuccessful();
});

it('allows an admin to load supermarket store order and dispute list pages', function (): void {
    $this->get(SmStoreResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful();
    $this->get(SmOrderResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful();
    $this->get(SmOrderDisputeResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful();
});

it('allows an admin to load supermarket category and master product list pages', function (): void {
    $this->get(SmCategoryResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful();
    $this->get(MasterProductResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful();
});

it('allows an admin to load the restaurant section hub', function (): void {
    $this->get(RestaurantSectionHub::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('نظرة عامة (المطاعم)');
});

it('allows an admin to load the cleaning overview command center', function (): void {
    $this->get(CleaningOverview::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('نظرة عامة (التنظيفات)');
});

it('uses section-specific overview labels and titles in both supported languages', function (): void {
    foreach ([
        'ar' => [
            RestaurantSectionHub::class => 'نظرة عامة (المطاعم)',
            SupermarketSectionHub::class => 'نظرة عامة (السوبرماركت)',
            CleaningOverview::class => 'نظرة عامة (التنظيفات)',
        ],
        'en' => [
            RestaurantSectionHub::class => 'Overview (Restaurants)',
            SupermarketSectionHub::class => 'Overview (Supermarkets)',
            CleaningOverview::class => 'Overview (Cleaning)',
        ],
    ] as $locale => $pages) {
        app()->setLocale($locale);

        foreach ($pages as $page => $title) {
            expect($page::getNavigationLabel())->toBe($title)
                ->and((new $page)->getTitle())->toBe($title);
        }
    }
});

it('injects the latin digits script into the admin panel head', function (): void {
    $this->get(CleaningOverview::getUrl([], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee("numberingSystem = 'latn'", escape: false);
});

it('keeps the existing neighborhood administration restriction and retires the worker coverage page', function (): void {
    $this->get(CleaningNeighborhoodResource::getUrl('index', [], isAbsolute: false))
        ->assertForbidden();
    $this->get('/admin/geographic-coverage')->assertNotFound();
});

it('denies direct neighborhood creation even for an admin', function (): void {
    $before = CleaningNeighborhood::query()->count();

    $this->get(CleaningNeighborhoodResource::getUrl('create', [], isAbsolute: false))
        ->assertForbidden();
    Livewire::test(CreateCleaningNeighborhood::class)->assertForbidden();

    expect(CleaningNeighborhood::query()->count())->toBe($before);
});

it('cannot use the retired create form to duplicate or insert neighborhoods', function (): void {
    $neighborhood = CleaningNeighborhood::factory()->create();
    $before = CleaningNeighborhood::query()->count();
    $snapshot = $neighborhood->fresh()->getRawOriginal();

    Livewire::test(CreateCleaningNeighborhood::class)->assertForbidden();

    expect(CleaningNeighborhood::query()->count())->toBe($before)
        ->and($neighborhood->fresh()->getRawOriginal())->toBe($snapshot);
});

it('denies direct neighborhood editing and preserves existing geography data', function (): void {
    $neighborhood = CleaningNeighborhood::factory()->create();
    $snapshot = $neighborhood->fresh()->getRawOriginal();

    $this->get(CleaningNeighborhoodResource::getUrl('edit', ['record' => $neighborhood], isAbsolute: false))
        ->assertForbidden();
    Livewire::test(EditCleaningNeighborhood::class, ['record' => $neighborhood->getRouteKey()])
        ->assertForbidden();

    expect($neighborhood->fresh()->getRawOriginal())->toBe($snapshot);
});

it('allows an admin to load the cleaning overview when a system alert targets a restaurant order', function (): void {
    $order = OrderFactory::new()->create();

    SystemAlert::query()->create([
        'booking_id' => $order->id,
        'booking_type' => Order::class,
        'alert_type' => AlertType::DelayedRating,
        'severity' => AlertSeverity::Medium,
        'status' => SystemAlertStatus::New,
        'payload' => [],
    ]);

    $this->get(CleaningOverview::getUrl([], isAbsolute: false))
        ->assertSuccessful();
});
