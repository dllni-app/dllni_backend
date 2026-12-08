<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Filament\Pages\RestaurantSectionHub;
use App\Filament\Pages\RestaurantStatsPage;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\RestaurantDisputes\Pages\ViewRestaurantOrderDispute;
use App\Filament\Resources\RestaurantDisputes\RelationManagers\RestaurantDisputeMessagesRelationManager;
use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use App\Filament\Resources\RestaurantFoodCategories\Pages\CreateRestaurantFoodCategory;
use App\Filament\Resources\RestaurantFoodCategories\Pages\ListRestaurantFoodCategories;
use App\Filament\Resources\RestaurantOwners\RestaurantOwnerResource;
use App\Filament\Resources\Restaurants\RestaurantResource;
use App\Filament\Support\RestaurantDisputeReview;
use App\Filament\Support\RestaurantOrderAttention;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Resturants\Enums\RestaurantDisputeStatus;
use Modules\Resturants\Models\FoodDiscoveryCategory;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Models\RestaurantOrderDispute;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['services.dallelni_search.meal_index_enabled' => false]);
    Filament::setCurrentPanel(filament()->getPanel('admin'));
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
});

function uxRestaurantDispute(Order $order, array $attributes = []): RestaurantOrderDispute
{
    return RestaurantOrderDispute::create(array_merge([
        'order_id' => $order->id,
        'user_id' => $order->user_id,
        'ticket_number' => 'REST-'.\Illuminate\Support\Str::uuid(),
        'description' => 'Missing item evidence',
        'status' => 'open',
    ], $attributes));
}

it('matches overview attention counts and table results without marking resolved disputes or normal pickup as errors', function (): void {
    $late = Order::factory()->create(['status' => 'preparing', 'estimated_ready_at' => now()->subMinutes(5)]);
    $ready = Order::factory()->create(['status' => 'ready_for_pickup', 'ready_for_pickup_at' => now()]);
    $resolved = Order::factory()->create(['status' => 'completed']);
    uxRestaurantDispute($resolved, ['status' => 'resolved']);
    $open = Order::factory()->create(['status' => 'completed']);
    uxRestaurantDispute($open);
    $future = Order::factory()->create(['status' => 'preparing', 'estimated_ready_at' => now()->addHour()]);
    expect(RestaurantOrderAttention::query(Order::query())->pluck('id')->sort()->values()->all())->toBe(collect([$late->id, $open->id])->sort()->values()->all());
    expect(RestaurantOrderAttention::label($late))->not->toBeNull()
        ->and(RestaurantOrderAttention::label($open))->not->toBeNull()
        ->and(RestaurantOrderAttention::label($ready))->toBeNull()
        ->and(RestaurantOrderAttention::label($resolved))->toBeNull()
        ->and(RestaurantOrderAttention::label($future))->toBeNull();
    Livewire::withQueryParams(['tab' => 'attention'])->test(ListOrders::class)->assertSet('activeTab', 'attention')
        ->assertCanSeeTableRecords([$late, $open])->assertCanNotSeeTableRecords([$ready, $resolved, $future]);
    $data = Livewire::test(RestaurantSectionHub::class)->instance()->getViewData();
    expect(collect($data['kpis'])->firstWhere('label', __('restaurant_admin.hub.kpis.attention_orders'))['value'])->toBe(2);
});

it('reviews and closes an ordinary dispute through authorized audited actions without creating a refund', function (): void {
    $order = Order::factory()->create();
    $dispute = uxRestaurantDispute($order);
    $message = $dispute->messages()->create(['sender_id' => $order->user_id, 'body' => 'Customer message evidence']);
    $this->get(RestaurantOrderDisputeResource::getUrl('view', ['record' => $dispute]))->assertOk()->assertSee('Missing item evidence');
    Livewire::test(RestaurantDisputeMessagesRelationManager::class, ['ownerRecord' => $dispute, 'pageClass' => ViewRestaurantOrderDispute::class])
        ->assertCanSeeTableRecords([$message]);
    $before = DB::table('customer_payment_refunds')->count();
    Livewire::test(ViewRestaurantOrderDispute::class, ['record' => $dispute->id])
        ->callAction('start_review', data: ['reason' => 'Evidence review'])->assertHasNoActionErrors();
    expect($dispute->fresh()->status)->toBe(RestaurantDisputeStatus::UnderReview);
    Livewire::test(ViewRestaurantOrderDispute::class, ['record' => $dispute->id])
        ->callAction('close_without_adjustment', data: ['reason' => 'Evidence supports closure'])->assertHasNoActionErrors();
    expect($dispute->fresh()->status)->toBe(RestaurantDisputeStatus::Closed)
        ->and($dispute->fresh()->resolution_type)->toBe('close')
        ->and($dispute->fresh()->resolved_by_user_id)->toBe(auth()->id())
        ->and(DB::table('customer_payment_refunds')->count())->toBe($before)
        ->and(Activity::query()->where('log_name', 'restaurant_order_disputes')->where('subject_id', $dispute->id)->count())->toBe(2);
    expect(fn () => app(RestaurantDisputeReview::class)->close($dispute, 'Repeated closure'))->toThrow(ValidationException::class);
});

it('blocks closure of a recorded financial dispute and blocks revoked or read-only users', function (): void {
    $order = Order::factory()->create();
    $dispute = uxRestaurantDispute($order, ['status' => 'under_review', 'resolution_type' => 'refund_partial', 'refund_amount' => 20]);
    $before = $dispute->fresh()->getRawOriginal();
    expect(fn () => app(RestaurantDisputeReview::class)->close($dispute, 'Bypass'))->toThrow(ValidationException::class);
    expect($dispute->fresh()->getRawOriginal())->toBe($before);
    $support = User::factory()->create();
    $support->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $support->givePermissionTo(Permission::findOrCreate('restaurant_disputes.view', 'web'));
    $update = Permission::findOrCreate('restaurant_disputes.update', 'web');
    $support->givePermissionTo($update);
    $this->actingAs($support);
    $support->revokePermissionTo($update);
    expect(fn () => app(RestaurantDisputeReview::class)->note($dispute, 'Revoked'))->toThrow(HttpException::class);
    expect($dispute->fresh()->getRawOriginal())->toBe($before);
});

it('generates immutable category identifiers and reorders the whole category list with catalog update authority', function (): void {
    Livewire::test(CreateRestaurantFoodCategory::class)->fillForm(['name_ar' => 'أطباق دمشقية', 'is_active' => true])->call('create')->assertHasNoFormErrors();
    $first = FoodDiscoveryCategory::query()->where('name_ar', 'أطباق دمشقية')->firstOrFail();
    $second = FoodDiscoveryCategory::create(['slug' => 'other-family', 'name_ar' => 'وجبات', 'is_active' => true, 'sort_order' => 5]);
    expect($first->slug)->not->toBeEmpty();
    $ids = FoodDiscoveryCategory::query()->whereNotIn('id', [$first->id, $second->id])->pluck('id')->all();
    $order = array_merge([$second->id, $first->id], $ids);
    Livewire::test(ListRestaurantFoodCategories::class)->call('reorderTable', $order)->assertHasNoErrors();
    expect($second->fresh()->sort_order)->toBe(1)->and($first->fresh()->sort_order)->toBe(2);
    $support = User::factory()->create();
    $support->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $support->givePermissionTo(Permission::findOrCreate('restaurant_catalog.view', 'web'));
    $this->actingAs($support);
    Livewire::test(ListRestaurantFoodCategories::class)->call('reorderTable', array_reverse($order))->assertHasNoErrors();
    expect($second->fresh()->sort_order)->toBe(1);
});

it('renders the grouped restaurant profile and restaurant owner list and detail pages', function (): void {
    $owner = User::factory()->create(['module_type' => UserModuleType::RestaurantSeller->value, 'name' => 'Restaurant owner evidence']);
    $restaurant = Restaurant::factory()->create(['user_id' => $owner->id, 'name' => 'Restaurant link evidence']);
    $this->get(RestaurantResource::getUrl('view', ['record' => $restaurant]))->assertOk()->assertSee('Restaurant link evidence');
    $this->get(RestaurantOwnerResource::getUrl('index'))->assertOk()->assertSee('Restaurant owner evidence');
    $this->get(RestaurantOwnerResource::getUrl('view', ['record' => $owner]))->assertOk()->assertSee('Restaurant link evidence');
});

it('paginates reports while keeping whole-period totals and supports changing granularity', function (): void {
    $restaurant = Restaurant::factory()->create();
    for ($i = 0; $i < 30; $i++) {
        Order::factory()->create(['restaurant_id' => $restaurant->id, 'status' => 'completed', 'total_amount' => 50, 'created_at' => now()->subDays($i)]);
    }
    $component = Livewire::test(RestaurantStatsPage::class)->set('groupBy', 'day');
    $data = $component->instance()->getViewData();
    expect($data['rows']->total())->toBe(30)->and($data['rows']->count())->toBe(25)->and($data['summary']['totalOrders'])->toBe(30);
    $component->set('reportPage', 2);
    expect($component->instance()->getViewData()['rows']->count())->toBe(5);
    $component->set('groupBy', 'restaurant')->assertSet('reportPage', 1);
    expect($component->instance()->getViewData()['rows']->total())->toBe(1)
        ->and($component->instance()->getViewData()['summary']['totalRevenue'])->toBe(1500.0);
});
