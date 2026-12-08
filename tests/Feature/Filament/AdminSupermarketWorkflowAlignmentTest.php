<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Filament\Pages\SupermarketSectionHub;
use App\Filament\Pages\SupermarketStatsPage;
use App\Filament\Resources\SmCategories\SmCategoryResource;
use App\Filament\Resources\SmCoupons\SmCouponResource;
use App\Filament\Resources\SmOffers\SmOfferResource;
use App\Filament\Resources\SmProducts\Pages\ViewSmProduct;
use App\Filament\Resources\SmProducts\SmProductResource;
use App\Filament\Resources\SmStores\RelationManagers\CommissionRulesRelationManager;
use App\Filament\Resources\SmStores\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\SmStores\SmStoreResource;
use App\Filament\Resources\SupermarketOwners\SupermarketOwnerResource;
use App\Models\User;
use Database\Factories\SmProductFactory;
use Database\Factories\SmStoreStaffFactory;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Modules\Supermarket\Enums\SmOrderStatus;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmStore;
use Modules\Supermarket\Models\SmStoreDocument;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Filament::setCurrentPanel(filament()->getPanel('admin'));

    $role = Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole($role);

    $this->actingAs($admin);
});

it('keeps store-owned catalog read only while exposing explicit audited moderation', function (): void {
    $store = SmStore::factory()->create();
    $product = SmProductFactory::new()->create([
        'store_id' => $store->id,
        'is_available' => true,
    ]);

    expect(SmProductResource::canEdit($product))->toBeFalse()
        ->and(SmProductResource::canModerate())->toBeTrue()
        ->and(SmCategoryResource::canCreate())->toBeFalse()
        ->and(SmCategoryResource::canEdit(new Modules\Supermarket\Models\SmCategory()))->toBeFalse()
        ->and(SmOfferResource::canEdit(new Modules\Supermarket\Models\SmOffer()))->toBeFalse()
        ->and(SmOfferResource::canModerate())->toBeTrue()
        ->and(SmCouponResource::canEdit(new Modules\Supermarket\Models\SmCoupon()))->toBeFalse()
        ->and(SmCouponResource::canModerate())->toBeTrue();

    Livewire::test(ViewSmProduct::class, ['record' => $product->getRouteKey()])
        ->assertActionExists('moderate_availability')
        ->callAction('moderate_availability', data: ['reason' => 'Policy moderation test'])
        ->assertHasNoActionErrors();

    expect((bool) $product->fresh()->is_available)->toBeFalse()
        ->and(Activity::query()
            ->where('log_name', 'supermarket_admin_overrides')
            ->where('subject_id', $product->id)
            ->where('description', 'supermarket_product_availability_override')
            ->exists())->toBeTrue();
});

it('connects store documents and commission rules directly to the store administration page', function (): void {
    $store = SmStore::factory()->create();

    expect(SmStoreResource::getRelations())
        ->toContain(DocumentsRelationManager::class)
        ->toContain(CommissionRulesRelationManager::class);

    $this->get(SmStoreResource::getUrl('view', ['record' => $store], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee($store->name);
});

it('surfaces expiring supermarket documents in the compliance attention queues', function (): void {
    $store = SmStore::factory()->create(['name' => 'Expiry Queue Store']);

    SmStoreDocument::query()->create([
        'store_id' => $store->id,
        'document_type' => 'commercial_registration',
        'file_path' => 'documents/test.pdf',
        'verification_status' => 'approved',
        'verified_at' => now()->subDay(),
        'verified_by_user_id' => auth()->id(),
        'expires_at' => now()->addDays(10),
    ]);

    $data = Livewire::test(SupermarketSectionHub::class)->instance()->getViewData();

    $compliance = collect($data['attentionGroups'])->firstWhere('key', 'compliance');
    $queue = collect($compliance['queues'] ?? [])->firstWhere('title', __('supermarket_admin.queues.expiring_documents'));

    expect($queue)->not->toBeNull()
        ->and($queue['count'])->toBe(1)
        ->and(collect($queue['items'])->pluck('label')->implode(' '))->toContain('Expiry Queue Store');
});

it('counts all matching documents but only previews three and leaves merchant catalog tasks off the overview', function (): void {
    foreach (range(1, 5) as $index) {
        $store = SmStore::factory()->create(['name' => 'Document review store '.$index]);
        SmStoreDocument::query()->create([
            'store_id' => $store->id,
            'document_type' => 'commercial_registration',
            'file_path' => 'documents/test-'.$index.'.pdf',
            'verification_status' => 'pending',
            'expires_at' => now()->addDays(10),
        ]);
    }

    $data = Livewire::test(SupermarketSectionHub::class)->instance()->getViewData();
    $queues = collect($data['attentionGroups'])->flatMap(fn (array $group): array => $group['queues']);
    $pending = $queues->firstWhere('title', __('supermarket_admin.queues.pending_documents'));
    $expiring = $queues->firstWhere('title', __('supermarket_admin.queues.expiring_documents'));

    expect($pending['count'])->toBe(5)
        ->and($pending['items'])->toHaveCount(3)
        ->and($expiring['count'])->toBe(5)
        ->and($expiring['items'])->toHaveCount(3)
        ->and($queues->pluck('title'))->not->toContain(__('supermarket_admin.queues.low_stock_products'))
        ->and($queues->pluck('title'))->not->toContain(__('supermarket_admin.queues.expiring_promotions'));

    $this->get($pending['url'])->assertSuccessful();
});

it('paginates supermarket reports without changing full period totals', function (): void {
    $store = SmStore::factory()->create();
    foreach (range(0, 25) as $day) {
        SmOrder::factory()->create([
            'store_id' => $store->id,
            'status' => SmOrderStatus::Completed->value,
            'total_amount' => 100,
            'created_at' => now()->subDays($day),
        ]);
    }

    $report = Livewire::test(SupermarketStatsPage::class);
    $grouped = $report->instance()->getViewData();
    expect($grouped['dailyStats']->total())->toBe(1)
        ->and((int) $grouped['dailyStats']->first()->orders_count)->toBe(26)
        ->and($grouped['summary']['totalRevenue'])->toEqual(2600);

    $report->set('groupBy', 'day');
    $first = $report->instance()->getViewData();
    expect($first['dailyStats']->count())->toBe(25)
        ->and($first['dailyStats']->total())->toBe(26)
        ->and($first['summary']['totalOrders'])->toBe(26)
        ->and($first['summary']['totalRevenue'])->toEqual(2600);

    $second = $report->set('reportPage', 2)->instance()->getViewData();
    expect($second['dailyStats']->count())->toBe(1)
        ->and($second['summary'])->toEqual($first['summary']);

    $report->set('search', 'No matching supermarket store')->assertSet('reportPage', 1);
    expect($report->instance()->getViewData()['summary']['totalOrders'])->toBe(0);
});

it('keeps supermarket employees out of the supermarket owners resource', function (): void {
    $owner = User::factory()->create([
        'module_type' => UserModuleType::SupermarketSeller->value,
    ]);
    $store = SmStore::factory()->create(['owner_user_id' => $owner->id]);

    $employee = User::factory()->create([
        'module_type' => UserModuleType::SupermarketSeller->value,
    ]);
    SmStoreStaffFactory::new()->create([
        'store_id' => $store->id,
        'user_id' => $employee->id,
        'is_active' => true,
    ]);

    $ids = SupermarketOwnerResource::getEloquentQuery()->pluck('id');

    expect($ids)->toContain($owner->id)
        ->and($ids)->not->toContain($employee->id);
});

it('shows normal pickup and historical disputes without false order exceptions', function (): void {
    $order = SmOrder::factory()->readyForPickup()->create();
    $dispute = \Database\Factories\SmOrderDisputeFactory::new()->create([
        'order_id' => $order->id,
        'status' => 'resolved',
    ]);
    $list = Livewire::test(\App\Filament\Resources\SmOrders\Pages\ListSmOrders::class);
    $list->assertTableColumnStateSet('attention', '—', $order);
    $list->set('activeTab', 'attention')->assertCanNotSeeTableRecords([$order]);
    $dispute->update(['status' => 'open']);
    Livewire::test(\App\Filament\Resources\SmOrders\Pages\ListSmOrders::class)
        ->assertTableColumnStateSet('attention', 'نزاع', $order)
        ->set('activeTab', 'attention')->assertCanSeeTableRecords([$order]);
    $this->get(\App\Filament\Resources\SmOrders\SmOrderResource::getUrl('view', ['record' => $order]))
        ->assertSuccessful()->assertSee($order->order_number)->assertSee('حالة دفع سابقة غير مؤكدة');
});

it('loads populated supermarket catalog and trust history pages and audits authorized promotion moderation', function (): void {
    $store = SmStore::factory()->create();
    $category = \Database\Factories\SmCategoryFactory::new()->create(['store_id' => $store->id]);
    $referenceCategory = \App\Models\MasterProductCategory::query()->create([
        'name' => 'Pantry', 'slug' => 'pantry-test', 'sort_order' => 1, 'is_active' => true,
    ]);
    $reference = \App\Models\MasterProduct::query()->create([
        'category_id' => $referenceCategory->id,
        'name' => 'Rice',
        'unit' => \App\Enums\MasterProductUnit::cases()[0]->value,
        'is_active' => true,
    ]);
    $product = SmProductFactory::new()->create([
        'store_id' => $store->id,
        'category_id' => $category->id,
        'master_product_id' => $reference->id,
        'price' => 10000,
    ]);
    $offer = \Database\Factories\SmOfferFactory::new()->create([
        'store_id' => $store->id,
        'offer_type' => 'percent',
        'promotion_type' => 'product_discount',
        'discount_percent' => 15,
        'starts_at' => now()->subDay(),
    ]);
    $offer->offerProducts()->create(['product_id' => $product->id]);
    $coupon = \Database\Factories\SmCouponFactory::new()->create([
        'store_id' => $store->id, 'type' => 'percentage', 'percent' => 20,
    ]);
    $trust = \Database\Factories\SmStoreTrustLogFactory::new()->create([
        'store_id' => $store->id, 'event_type' => 'admin_manual_adjustment', 'score_after' => 85, 'score_delta' => 5,
    ]);
    foreach ([
        [SmCategoryResource::class, $category],
        [SmProductResource::class, $product],
        [SmOfferResource::class, $offer],
        [SmCouponResource::class, $coupon],
        [\App\Filament\Resources\MasterProducts\MasterProductResource::class, $reference],
        [\App\Filament\Resources\MasterProductCategories\MasterProductCategoryResource::class, $referenceCategory],
        [\App\Filament\Resources\SmStoreTrustLogs\SmStoreTrustLogResource::class, $trust],
    ] as [$resource, $record]) {
        $this->get($resource::getUrl('index'))->assertSuccessful();
        $this->get($resource::getUrl('view', ['record' => $record]))->assertSuccessful();
    }
    expect($product->fresh()->effectivePrice())->toBe(8500);
    expect(\App\Filament\Resources\MasterProductCategories\MasterProductCategoryResource::canDelete($referenceCategory))->toBeFalse();
    Livewire::test(\App\Filament\Resources\SmOffers\Pages\ViewSmOffer::class, ['record' => $offer->getRouteKey()])
        ->callAction('moderate_offer', data: ['is_active' => false, 'reason' => 'Invalid advertised offer'])
        ->assertHasNoActionErrors();
    Livewire::test(\App\Filament\Resources\SmCoupons\Pages\ViewSmCoupon::class, ['record' => $coupon->getRouteKey()])
        ->callAction('moderate_coupon', data: ['is_active' => false, 'reason' => 'Invalid advertised coupon'])
        ->assertHasNoActionErrors();
    expect($offer->fresh()->is_active)->toBeFalse()
        ->and($coupon->fresh()->is_active)->toBeFalse()
        ->and(Activity::query()->where('description', 'supermarket_offer_moderation_override')->where('subject_id', $offer->id)->exists())->toBeTrue()
        ->and(Activity::query()->where('description', 'supermarket_coupon_moderation_override')->where('subject_id', $coupon->id)->exists())->toBeTrue();

    $reader = User::factory()->create();
    $reader->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $reader->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('supermarket_catalog.view', 'web'));
    $this->actingAs($reader->fresh());
    Livewire::test(\App\Filament\Resources\SmOffers\Pages\ViewSmOffer::class, ['record' => $offer->getRouteKey()])->assertActionHidden('moderate_offer');
    Livewire::test(\App\Filament\Resources\SmCoupons\Pages\ViewSmCoupon::class, ['record' => $coupon->getRouteKey()])->assertActionHidden('moderate_coupon');
});

it('records dispute decisions and prevents read only reviewers from changing them', function (): void {
    $dispute = \Database\Factories\SmOrderDisputeFactory::new()->create();
    $admin = auth()->id();
    Livewire::test(\App\Filament\Resources\SmOrderDisputes\Pages\ViewSmOrderDispute::class, ['record' => $dispute->getRouteKey()])
        ->callAction('review')->assertHasNoActionErrors();
    expect($dispute->fresh()->status->value)->toBe('under_review');
    Livewire::test(\App\Filament\Resources\SmOrderDisputes\Pages\ViewSmOrderDispute::class, ['record' => $dispute->getRouteKey()])
        ->callAction('resolve', data: ['resolution_notes' => 'Reviewed the evidence.'])->assertHasNoActionErrors();
    $dispute->refresh();
    expect($dispute->status->value)->toBe('resolved')
        ->and($dispute->resolved_by_user_id)->toBe($admin)
        ->and($dispute->resolved_at)->not->toBeNull()
        ->and($dispute->resolution_notes)->toBe('Reviewed the evidence.');
    expect(Activity::query()->where('log_name', 'supermarket_disputes')->where('subject_id', $dispute->id)->count())->toBe(2);

    $reader = User::factory()->create();
    $reader->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $reader->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('supermarket_disputes.view', 'web'));
    $this->actingAs($reader->fresh());
    Livewire::test(\App\Filament\Resources\SmOrderDisputes\Pages\ViewSmOrderDispute::class, ['record' => $dispute->getRouteKey()])
        ->assertActionHidden('reopen');
});

it('reviews supermarket documents with reviewer metadata and private attachment access', function (): void {
    \Illuminate\Support\Facades\Storage::fake('local');
    \Illuminate\Support\Facades\Storage::disk('local')->put('documents/review.pdf', '%PDF-1.4 document');
    $document = SmStoreDocument::query()->create([
        'store_id' => SmStore::factory()->create()->id,
        'document_type' => 'commercial_registration',
        'file_path' => 'documents/review.pdf',
        'verification_status' => 'pending',
    ]);
    $admin = auth()->id();
    Livewire::test(\App\Filament\Resources\SmStoreDocuments\Pages\ViewSmStoreDocument::class, ['record' => $document->getRouteKey()])
        ->assertActionEnabled('attachment')
        ->callAction('attachment')->assertFileDownloaded('review.pdf');
    Livewire::test(\App\Filament\Resources\SmStoreDocuments\Pages\ViewSmStoreDocument::class, ['record' => $document->getRouteKey()])
        ->callAction('approve')->assertHasNoActionErrors();
    $document->refresh();
    expect($document->verification_status)->toBe('approved')
        ->and($document->verified_by_user_id)->toBe($admin)
        ->and($document->verified_at)->not->toBeNull();
    $document->update(['file_path' => '../.env']);
    Livewire::test(\App\Filament\Resources\SmStoreDocuments\Pages\ViewSmStoreDocument::class, ['record' => $document->getRouteKey()])
        ->assertActionDisabled('attachment');
    $reader = User::factory()->create();
    $reader->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $reader->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('supermarket_stores.view', 'web'));
    $this->actingAs($reader->fresh());
    Livewire::test(\App\Filament\Resources\SmStoreDocuments\Pages\ViewSmStoreDocument::class, ['record' => $document->getRouteKey()])
        ->assertActionHidden('reject');
});
