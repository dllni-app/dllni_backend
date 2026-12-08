<?php

declare(strict_types=1);

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\SystemAlertStatus;
use App\Filament\Pages\DeliveryOperationsHub;
use App\Filament\Pages\PlatformDeliveryReports;
use App\Filament\Pages\PlatformFinancialOperations;
use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use App\Filament\Resources\DeliveryDisputes\Pages\ViewDeliveryDispute;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Resources\DeliveryOrders\Pages\ViewDeliveryOrder;
use App\Filament\Resources\SystemAlerts\Pages\ViewSystemAlert;
use App\Models\Dispute;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\DeliverySystemAlertGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryDriverLocation;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Notifications\DeliveryCanonicalNotification;
use Modules\Delivery\Services\DeliveryCollectionService;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Services\DeliveryReportService;
use Modules\Delivery\Services\FinancialLedgerService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
});

it('does not initialize or synchronize company accounts from the admin profile', function (): void {
    $company = DeliveryCompany::factory()->create();
    expect($company->financialAccounts()->count())->toBe(0);
    $this->get(DeliveryCompanyResource::getUrl('view', ['record' => $company], isAbsolute: false))
        ->assertSuccessful()->assertSee('لم يتم تهيئة حساب مالي');
    expect($company->financialAccounts()->count())->toBe(0);

    $account = DeliveryFinancialAccount::query()->create([
        'owner_type' => DeliveryCompany::class, 'owner_id' => $company->id, 'currency' => 'USD',
        'financial_limit' => '25.00', 'current_balance' => '12.50',
    ]);
    $this->get(DeliveryCompanyResource::getUrl('view', ['record' => $company], isAbsolute: false))
        ->assertSuccessful()->assertSee('USD')->assertSee('12.50');
    expect($company->financialAccounts()->count())->toBe(1)
        ->and($account->fresh()->financial_limit)->toBe('25.00');
});

it('separates delivery ledger balances and postings by currency and owner', function (): void {
    $company = DeliveryCompany::factory()->create();
    $driver = DeliveryDriver::factory()->create(['company_id' => $company->id]);
    $ledger = app(FinancialLedgerService::class);
    foreach ([[$company, 'SYP', 100.25], [$company, 'USD', 5.50], [$driver, 'SYP', 20.75]] as [$owner, $currency, $amount]) {
        $ledger->ensureAccount($owner, $currency);
        $ledger->recordTransaction($owner, 'manual_adjustment_debit', 'debit', $amount, currency: $currency);
    }
    $page = Livewire::test(PlatformFinancialOperations::class)->set('focus', 'delivery');
    $totals = collect($page->instance()->getViewData()['delivery'])->keyBy(fn ($row) => $row['owner_type'].':'.$row['currency']);
    expect($totals)->toHaveCount(3)
        ->and((float) $totals[DeliveryCompany::class.':SYP']['debits'])->toBe(100.25)
        ->and((float) $totals[DeliveryCompany::class.':USD']['balance'])->toBe(5.5)
        ->and((float) $totals[DeliveryDriver::class.':SYP']['balance'])->toBe(20.75);
    $page->set('deliveryCurrency', 'USD')->set('deliveryOwner', 'company')->assertHasNoErrors();
    $filtered = $page->instance()->getViewData();
    expect($filtered['delivery'])->toHaveCount(1)
        ->and($filtered['recentTransactions']->total())->toBe(1);
});

it('posts an exact collection once per submission and rejects mismatched replays and stale balances', function (): void {
    config(['delivery.pricing.default_currency' => 'SYP']);
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    $ledger = app(FinancialLedgerService::class);
    $account = $ledger->ensureAccount($company, 'SYP');
    $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 100.25, currency: 'SYP');
    $service = app(DeliveryCollectionService::class);
    $actor = (int) auth()->id();
    $intent = (string) Str::uuid();
    $first = $service->recordManualCollection($company, '10.25', 'Synthetic collection', $actor, $intent, '100.25', 'SYP', 'QA-ISSUER:RECEIPT-1', true);
    $replay = $service->recordManualCollection($company, '10.25', 'Synthetic collection', $actor, $intent, '100.25', 'SYP', ' qa-issuer:receipt-1 ', true);
    expect($first->id)->toBe($replay->id)
        ->and($account->fresh()->current_balance)->toBe('90.00')
        ->and(DeliveryFinancialTransaction::query()->where('settlement_intent', $intent)->count())->toBe(1);
    expect(fn () => $service->recordManualCollection($company, '11.25', 'Synthetic collection', $actor, $intent, '100.25', 'SYP', 'QA-ISSUER:RECEIPT-1', true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordManualCollection($other, '10.25', 'Synthetic collection', $actor, $intent, '0.00', 'SYP', 'QA-ISSUER:RECEIPT-1', true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordManualCollection($company, '1.005', null, $actor, (string) Str::uuid(), '90.00', 'SYP', 'QA-ISSUER:INVALID-SCALE', true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordManualCollection($company, '10.25', null, $actor, (string) Str::uuid(), '100.25', 'SYP', 'QA-ISSUER:STALE', true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordManualCollection($company, '10.25', null, $actor, (string) Str::uuid(), '90.00', 'SYP', 'QA-ISSUER:RECEIPT-1', true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordManualCollection($company, '10.25', null, $actor, (string) Str::uuid(), '90.00', 'SYP', 'QA-ISSUER:UNREVIEWED', false))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordManualCollection($other, '10.25', null, $actor, (string) Str::uuid(), '0.00', 'SYP', 'QA-ISSUER:RECEIPT-1', true))
        ->toThrow(InvalidArgumentException::class);
    $second = $service->recordManualCollection($company, '10.25', 'Distinct payment', $actor, (string) Str::uuid(), '90.00', 'SYP', 'QA-ISSUER:RECEIPT-2', true);
    expect($second->id)->not->toBe($first->id)
        ->and($account->fresh()->current_balance)->toBe('79.75')
        ->and(DeliveryFinancialTransaction::query()->where('transaction_type', 'collection_credit')->count())->toBe(2)
        ->and($other->financialAccounts()->count())->toBe(0);
});

it('shares active and attention counts without treating normal search as failed', function (): void {
    $company = DeliveryCompany::factory()->create();
    $blocked = DeliveryCompany::factory()->create(['is_suspended' => true, 'suspension_reason' => 'financial']);
    DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    DeliveryDriver::factory()->available()->create(['company_id' => $blocked->id]);
    $availableButOverLimit = DeliveryCompany::factory()->create(['financial_limit' => '100.00']);
    DeliveryFinancialAccount::query()->create([
        'owner_type' => DeliveryCompany::class, 'owner_id' => $availableButOverLimit->id,
        'currency' => 'SYP', 'financial_limit' => '100.00', 'current_balance' => '100.00',
    ]);
    DeliveryDriver::factory()->available()->create(['company_id' => $availableButOverLimit->id]);
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'new']);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'searching_for_driver']);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped']);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'returning_to_merchant']);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now()]);
    $data = Livewire::test(DeliveryOperationsHub::class)->instance()->getViewData();
    $metrics = collect($data['overviewKpis'])->pluck('value', 'label');
    expect($metrics['طلبات نشطة'])->toBe(3)
        ->and($metrics['تحتاج انتباه'])->toBe(2)
        ->and($metrics['مندوبون متاحون'])->toBe(1)
        ->and($metrics)->toHaveCount(3);
    expect(\App\Filament\Company\Support\OperationalOrders::query(DeliveryOrder::query()->where('company_id', $company->id), 'completed_today')->count())->toBe(1);
});

it('hides current driver coordinates on historical order details and disallows custody cancellation', function (): void {
    $company = DeliveryCompany::factory()->create();
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    DeliveryDriverLocation::query()->create(['driver_id' => $driver->id, 'latitude' => '35.12345678', 'longitude' => '36.12345678', 'recorded_at' => now()]);
    $old = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'completed']);
    $current = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'picked_up', 'picked_up_at' => now()]);
    $this->get(DeliveryOrderResource::getUrl('view', ['record' => $old], isAbsolute: false))->assertSuccessful()->assertDontSee('35.12345678');
    $this->get(DeliveryOrderResource::getUrl('view', ['record' => $current], isAbsolute: false))->assertSuccessful()->assertSee('35.12345678');
    Livewire::test(ViewDeliveryOrder::class, ['record' => $current->getRouteKey()])
        ->assertActionHidden('cancel')->assertActionHidden('recover_assignment');
});

it('preserves incident attribution across recovery and does not penalize the replacement driver', function (): void {
    Queue::fake();
    config(['delivery.trust.dispute_penalty' => 10, 'delivery.financial.dispute_penalty_amount' => 0]);
    $company = DeliveryCompany::factory()->create();
    $a = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id, 'trust_score' => 100]);
    $b = DeliveryDriver::factory()->available()->create(['company_id' => $company->id, 'trust_score' => 100]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $a->id, 'status' => 'accepted', 'accepted_at' => now()]);
    $dispute = Dispute::query()->create([
        'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'ticket_number' => 'ADMIN-ATTRIBUTION-A',
        'description' => 'Reported before recovery', 'category' => 'other', 'status' => 'open',
    ]);
    expect((int) $dispute->delivery_incident_driver_id)->toBe($a->id);
    $role = Role::findOrCreate('delivery_company_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('delivery_orders.update', 'web'));
    $company->owner->assignRole($role);
    app(DeliveryOrderService::class)->recoverAssignment($order, $company->owner_user_id, $a->id, $order->accepted_at->toIso8601String(), 'Before pickup');
    // Synthetic second assignment fixture, after the actual recovery transition.
    $order->refresh()->update(['driver_id' => $b->id, 'status' => 'accepted', 'accepted_at' => now()]);
    $late = Dispute::query()->create([
        'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'ticket_number' => 'ADMIN-ATTRIBUTION-LATE',
        'description' => 'Ambiguous complaint after recovery', 'category' => 'other', 'status' => 'open',
    ]);
    expect($late->delivery_incident_driver_id)->toBeNull();
    Livewire::test(ViewDeliveryDispute::class, ['record' => $dispute->getRouteKey()])
        ->callAction('add_message', data: ['body' => 'Evidence requested'])->assertHasNoActionErrors()
        ->callAction('start_review', data: ['reason' => 'Review original assignment'])->assertHasNoActionErrors()
        ->callAction('decide', data: ['resolution' => 'worker_penalty', 'reason' => 'Verified incident evidence'])->assertHasNoActionErrors()
        ->assertActionHidden('decide');
    expect($dispute->fresh()->resolution)->toBe(DisputeResolution::WorkerPenalty)
        ->and($dispute->fresh()->status)->toBe(DisputeStatus::Resolved)
        ->and($a->fresh()->trust_score)->toBe(90)
        ->and($a->fresh()->open_disputes_count)->toBe(0)
        ->and($b->fresh()->trust_score)->toBe(100)
        ->and($b->fresh()->open_disputes_count)->toBe(0)
        ->and($dispute->trustLogs()->count())->toBe(1);
    Notification::assertSentTo($a->user, DeliveryCanonicalNotification::class,
        fn ($notification) => $notification->toArray($a->user)['canonical_type'] === 'delivery.dispute.message');
    Notification::assertNotSentTo($b->user, DeliveryCanonicalNotification::class,
        fn ($notification) => $notification->toArray($b->user)['canonical_type'] === 'delivery.dispute.message');
});

it('acknowledges but does not resolve a persistent derived delivery alert', function (): void {
    $order = DeliveryOrder::factory()->create(['status' => 'stopped']);
    $generator = app(DeliverySystemAlertGenerator::class);
    $generator->handle();
    $query = SystemAlert::query()->where('booking_type', 'delivery_order')->where('booking_id', $order->id)->where('alert_type', 'delivery_dispatch_exhausted');
    $alert = (clone $query)->sole();
    Livewire::test(ViewSystemAlert::class, ['record' => $alert->getRouteKey()])
        ->assertSee($alert->alert_type->label())
        ->assertSee($alert->severity->label())
        ->assertSee($alert->status->label())
        ->assertSee(\App\Support\BookingMorphTypeLabel::resolve('delivery_order'))
        ->callAction('acknowledge')->assertHasNoActionErrors()
        ->callAction('resolve', data: ['resolution_note' => 'Note alone cannot clear this'])->assertHasNoActionErrors();
    expect($alert->fresh()->status)->toBe(SystemAlertStatus::Acknowledged)
        ->and($order->fresh()->status)->toBe('stopped');
    $generator->handle();
    expect((clone $query)->count())->toBe(1);
    $order->update(['status' => 'searching_for_driver']);
    $generator->handle();
    expect($alert->fresh()->status)->toBe(SystemAlertStatus::Resolved);
    $order->update(['status' => 'stopped']);
    $generator->handle();
    expect((clone $query)->count())->toBe(2)->and((clone $query)->where('status', 'new')->count())->toBe(1);
});

it('rejects platform operations for inactive administrators and tenant actors with tenant grants', function (): void {
    $admin = auth()->user();
    $admin->update(['is_active' => false]);
    $this->get(DeliveryOperationsHub::getUrl([], isAbsolute: false))->assertForbidden();

    $company = DeliveryCompany::factory()->create();
    $role = Role::findOrCreate('delivery_company_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('delivery_companies.update', 'web'));
    $company->owner->assignRole($role);
    $this->actingAs($company->owner);
    $this->get(DeliveryCompanyResource::getUrl('view', ['record' => $company], isAbsolute: false))->assertForbidden();
    expect(DeliveryCompanyResource::canViewAny())->toBeFalse();
});

it('scopes the operations hub and shared platform reports to the selected company and source', function (): void {
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    DeliveryDriver::factory()->available()->create(['company_id' => $other->id]);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now()]);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped']);
    DeliveryOrder::factory()->create(['company_id' => $other->id, 'status' => 'stopped']);

    $hub = Livewire::test(DeliveryOperationsHub::class)->set('companyFilter', (string) $company->id)->assertHasNoErrors();
    $metrics = collect($hub->instance()->getViewData()['overviewKpis'])->pluck('value', 'label');
    expect($metrics['تحتاج انتباه'])->toBe(1)->and($metrics['مندوبون متاحون'])->toBe(1);

    $this->get(PlatformDeliveryReports::getUrl(isAbsolute: false))->assertSuccessful();
    $page = Livewire::test(PlatformDeliveryReports::class)->set('companyFilter', (string) $company->id)
        ->set('periodDays', 7)->set('sourceFilter', 'restaurant_order')->assertHasNoErrors();
    $report = $page->instance()->getViewData()['report'];
    expect($report['performance']['counts']['created'])->toBe(2)
        ->and($report['performance']['counts']['completed'])->toBe(1)
        ->and($report['driverAvailability']['total'])->toBe(1)
        ->and($report['financial'])->toBeEmpty();
    $page->set('sourceFilter', 'supermarket_order')->assertHasNoErrors();
    expect($page->instance()->getViewData()['report']['performance']['counts']['created'])->toBe(0);

    $companyReport = app(DeliveryReportService::class)->summary($company, 7);
    expect($companyReport['financial'])->toBeEmpty()->and($company->financialAccounts()->count())->toBe(0);
});

it('scopes reconciliation findings and historical statement evidence without writing ledger records', function (): void {
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    $ledger = app(FinancialLedgerService::class);
    $account = $ledger->ensureAccount($company, 'USD');
    $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 10.25, currency: 'USD');
    $transaction = $account->transactions()->sole();
    $transaction->forceFill(['created_at' => now()->subDays(120)])->save();
    $usd = DeliveryOrder::factory()->create(['company_id' => $company->id, 'currency' => 'USD', 'status' => 'completed', 'delivery_fee' => '15.25']);
    DeliveryOrder::factory()->create(['company_id' => $company->id, 'currency' => 'SYP', 'status' => 'completed', 'delivery_fee' => '20.00']);
    DeliveryOrder::factory()->create(['company_id' => $other->id, 'currency' => 'USD', 'status' => 'completed', 'delivery_fee' => '25.00']);
    $before = $account->fresh()->getRawOriginal();
    $component = Livewire::test(PlatformFinancialOperations::class)->set('focus', 'delivery')
        ->set('companyFilter', (string) $company->id)
        ->set('deliveryCurrency', 'USD')->set('reconciliationIssue', 'missing_fee')
        ->call('scanDeliveryReconciliation')->assertHasNoErrors()
        ->assertSet('deliveryReconciliation.total', 1)
        ->assertSet('deliveryReconciliation.samples.0.id', $usd->id)
        ->assertSet('deliveryReconciliation.samples.0.label', $usd->order_number);
    $scan = $component->get('deliveryReconciliation');
    expect($scan['samples'][0]['url'])->toBe(DeliveryOrderResource::getUrl('view', ['record' => $usd]));
    $component->set('deliveryReference', (string) $transaction->id);
    expect($component->instance()->getViewData()['recentTransactions']->total())->toBe(1)
        ->and($account->fresh()->getRawOriginal())->toBe($before);
    $component->set('companyFilter', (string) $other->id)->assertSet('deliveryReconciliation', null);
    $component->set('deliveryReference', (string) $transaction->id);
    expect($component->instance()->getViewData()['recentTransactions']->total())->toBe(0);
});

it('finds linked merchant order references and filters by creation date in the actual admin list', function (): void {
    $company = DeliveryCompany::factory()->create();
    $restaurant = \Modules\Resturants\Models\Restaurant::factory()->create(['name' => 'Unique QA Merchant']);
    $source = \Modules\Resturants\Models\Order::factory()->create(['restaurant_id' => $restaurant->id, 'order_number' => 'QA-COMMERCE-REF', 'order_type' => 'delivery']);
    $linked = DeliveryOrder::factory()->create([
        'company_id' => $company->id, 'order_number' => 'QA-DELIVERY-LINKED', 'source_type' => 'restaurant_order', 'source_id' => $source->id,
        'created_at' => now()->subDays(2),
    ]);
    $manual = DeliveryOrder::factory()->create([
        'company_id' => $company->id, 'order_number' => 'QA-DELIVERY-OTHER-MERCHANT', 'created_at' => now(),
    ]);
    $page = Livewire::test(\App\Filament\Resources\DeliveryOrders\Pages\ListDeliveryOrders::class);
    $page->searchTable('QA-COMMERCE-REF')->assertCanSeeTableRecords([$linked])->assertCanNotSeeTableRecords([$manual]);
    $page->searchTable('')->filterTable('merchant_name', ['name' => 'Unique QA Merchant'])
        ->assertCanSeeTableRecords([$linked])->assertCanNotSeeTableRecords([$manual]);
    $page->removeTableFilters()->filterTable('created_period', ['from' => today()->toDateString(), 'through' => today()->toDateString()])
        ->assertCanSeeTableRecords([$manual])->assertCanNotSeeTableRecords([$linked]);
});

it('paginates recorded order history and dispute messages instead of loading every entry', function (): void {
    $company = DeliveryCompany::factory()->create();
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id]);
    foreach (range(1, 26) as $i) {
        $order->events()->create(['from_status' => 'new', 'to_status' => 'searching_for_driver', 'actor_type' => 'user', 'actor_id' => auth()->id(), 'note' => 'Audit event '.$i]);
    }
    $dispute = Dispute::query()->create([
        'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'ticket_number' => 'QA-HISTORY',
        'description' => 'History fixture', 'category' => 'other', 'status' => 'open',
    ]);
    foreach (range(1, 26) as $i) {
        $dispute->messages()->create(['sender_id' => auth()->id(), 'sender_type' => 'user', 'body' => 'Message '.$i]);
    }
    Livewire::withoutLazyLoading()->test(\App\Filament\Resources\DeliveryOrders\RelationManagers\OrderEventsRelationManager::class, [
        'ownerRecord' => $order, 'pageClass' => ViewDeliveryOrder::class,
    ])->assertCanSeeTableRecords([$order->events()->latest('id')->first()])
        ->assertCanNotSeeTableRecords([$order->events()->oldest('id')->first()]);
    Livewire::withoutLazyLoading()->test(\App\Filament\Resources\DeliveryDisputes\RelationManagers\DisputeMessagesRelationManager::class, [
        'ownerRecord' => $dispute, 'pageClass' => ViewDeliveryDispute::class,
    ])->assertCanSeeTableRecords([$dispute->messages()->latest('id')->first()])
        ->assertCanNotSeeTableRecords([$dispute->messages()->oldest('id')->first()]);
});

it('requires actual platform membership for finance and rejects a viewer settlement invocation', function (): void {
    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('Accountant', 'web'));
    $viewer->givePermissionTo(Permission::findOrCreate('platform_finance.view', 'web'));
    $company = DeliveryCompany::factory()->create();
    $this->actingAs($viewer);
    expect(PlatformFinancialOperations::canAccess())->toBeTrue()
        ->and(PlatformFinancialOperations::canReviewPaymentExceptions())->toBeFalse();
    expect(fn () => app(DeliveryCollectionService::class)->recordManualCollection(
        $company, '10.00', 'Unauthorized fixture', $viewer->id, (string) Str::uuid(), '0.00', 'SYP'
    ))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($company->financialAccounts()->count())->toBe(0);
    $viewer->removeRole('Accountant');
    expect(PlatformFinancialOperations::canAccess())->toBeFalse();
});

it('uses canonical filter URLs for the admin attention drill-down', function (): void {
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    $local = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped', 'order_number' => 'QA-ATTENTION-LOCAL']);
    $foreign = DeliveryOrder::factory()->create(['company_id' => $other->id, 'status' => 'stopped', 'order_number' => 'QA-ATTENTION-FOREIGN']);
    $normal = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'searching_for_driver', 'order_number' => 'QA-ATTENTION-NORMAL']);
    $hub = Livewire::test(DeliveryOperationsHub::class)->set('companyFilter', (string) $company->id);
    $url = collect($hub->instance()->getViewData()['overviewKpis'])->firstWhere('label', 'تحتاج انتباه')['url'];
    $this->get($url)->assertSuccessful()->assertSee($local->order_number)
        ->assertDontSee($foreign->order_number)->assertDontSee($normal->order_number);
});

it('audits platform dispatch pause and resume without interrupting active custody or clearing financial holds', function (): void {
    $company = DeliveryCompany::factory()->create(['financial_limit' => '1000.00']);
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    $idle = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    $order = DeliveryOrder::factory()->create([
        'company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'picked_up',
        'picked_up_at' => now(),
    ]);
    $waiting = DeliveryOrder::factory()->create([
        'company_id' => $company->id, 'driver_id' => null, 'status' => 'searching_for_driver',
    ]);
    $admin = auth()->user();
    $page = Livewire::test(\App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany::class, ['record' => $company->id]);
    $page->callAction('pause_dispatch', data: ['reason' => 'Synthetic governance review'])->assertNotified();
    $company->refresh();
    expect($company->platform_dispatch_paused_at)->not->toBeNull()
        ->and($company->platform_dispatch_pause_reason)->toBe('Synthetic governance review')
        ->and($company->is_suspended)->toBeFalse()
        ->and(\Modules\Delivery\Support\DeliveryWorkEligibility::mayReceiveWork($company))->toBeFalse()
        ->and(\Modules\Delivery\Support\DeliveryWorkEligibility::completionOnly($driver->fresh()))->toBeTrue()
        ->and(\Modules\Delivery\Support\DeliveryWorkEligibility::mayAuthenticate($idle->fresh()))->toBeFalse();
    expect(\Modules\Delivery\Support\DeliveryWorkEligibility::companyAcceptsWorkQuery(DeliveryCompany::query())->whereKey($company->id)->exists())->toBeFalse();
    app(\Modules\Delivery\Jobs\RestrictCompanyDispatchJob::class, ['companyId' => $company->id])->handle(app(\Modules\Delivery\Services\DeliveryOrderService::class));
    expect($waiting->fresh()->status)->toBe('stopped')
        ->and($order->fresh()->status)->toBe('picked_up')
        ->and((int) $order->fresh()->driver_id)->toBe($driver->id);

    \Laravel\Sanctum\Sanctum::actingAs($driver->user);
    $this->getJson('/api/v1/delivery/driver/me')->assertOk()->assertJsonPath('data.completionOnly', true);
    $this->getJson('/api/v1/delivery/driver/orders/current')->assertOk()->assertJsonPath('data.id', $order->id);
    $this->patchJson('/api/v1/delivery/driver/availability', ['availabilityStatus' => 'available'])->assertStatus(409);
    $this->postJson("/api/v1/delivery/driver/orders/{$order->id}/deliver")->assertOk();
    expect($order->fresh()->status)->toBe('completed');

    auth()->shouldUse('web');
    $this->actingAs($admin, 'web');
    $account = app(FinancialLedgerService::class)->ensureAccount($company->fresh(), 'SYP');
    $company->forceFill(['is_suspended' => true, 'suspension_reason' => 'financial'])->save();
    $account->forceFill(['is_suspended' => true, 'suspension_reason' => 'financial'])->save();
    Livewire::test(\App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany::class, ['record' => $company->id])
        ->callAction('resume_dispatch', data: ['reason' => 'Governance review complete'])->assertNotified();
    expect($company->fresh()->platform_dispatch_paused_at)->toBeNull()
        ->and($company->fresh()->suspension_reason)->toBe('financial')
        ->and(\Modules\Delivery\Support\DeliveryWorkEligibility::mayReceiveWork($company->fresh()))->toBeFalse()
        ->and(\Spatie\Activitylog\Models\Activity::query()->where('log_name', 'delivery_company_governance')->count())->toBe(2);
});

it('rejects company governance mutation by a tenant or a platform viewer', function (): void {
    $company = DeliveryCompany::factory()->create();
    $service = app(\Modules\Delivery\Services\DeliveryCompanyGovernanceService::class);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('Accountant', 'web'));
    $actor->givePermissionTo(Permission::findOrCreate('delivery_companies.view', 'web'));
    $this->actingAs($actor);
    expect(fn () => $service->setDispatchPaused($company, true, 'Forbidden'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $actor->assignRole(Role::findOrCreate('delivery_company_admin', 'web'));
    $actor->removeRole('Accountant');
    $actor->givePermissionTo(Permission::findOrCreate('delivery_companies.update', 'web'));
    expect(fn () => $service->setDispatchPaused($company, true, 'Forbidden'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($company->fresh()->platform_dispatch_paused_at)->toBeNull();
});

it('requires receipt review in the admin collection action and keeps historical evidence read only', function (): void {
    config(['delivery.pricing.default_currency' => 'SYP']);
    $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
    $ledger = app(FinancialLedgerService::class);
    $account = $ledger->ensureAccount($company, 'SYP');
    $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 100.25, currency: 'SYP');
    $page = Livewire::test(\App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany::class, ['record' => $company->id]);
    $data = [
        'settlement_intent' => (string) Str::uuid(), 'currency' => 'SYP', 'expected_balance' => '100.25',
        'amount' => '10.25', 'evidence_reference' => 'QA-ISSUER:ADMIN-RECEIPT', 'evidence_reviewed' => false,
    ];
    $page->callAction('record_collection', data: $data)->assertHasActionErrors();
    expect($account->fresh()->current_balance)->toBe('100.25');
    $page = Livewire::test(\App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany::class, ['record' => $company->id]);
    $page->callAction('record_collection', data: [...$data, 'evidence_reviewed' => true])->assertHasNoActionErrors()->assertNotified();
    $transaction = $account->transactions()->where('transaction_type', 'collection_credit')->sole();
    expect($transaction->settlement_evidence_reference)->toBe('QA-ISSUER:ADMIN-RECEIPT')
        ->and($account->fresh()->current_balance)->toBe('90.00');
    expect(\Spatie\Activitylog\Models\Activity::query()->where('log_name', 'delivery_finance')
        ->where('description', 'delivery_settlement_recorded')->count())->toBe(1);
    $legacy = DeliveryFinancialTransaction::query()->create([
        'account_id' => $account->id, 'transaction_type' => 'collection_credit', 'direction' => 'credit',
        'amount' => '1.00', 'balance_before' => '90.00', 'balance_after' => '89.00',
    ]);
    $scan = app(\Modules\Delivery\Services\DeliveryReconciliationService::class)
        ->scan($company, 20, 'SYP', 'legacy_collection_evidence_missing');
    expect($scan['total'])->toBe(1)->and($scan['samples'][0]['id'])->toBe($legacy->id)
        ->and($legacy->fresh()->settlement_evidence_key)->toBeNull()
        ->and($account->fresh()->current_balance)->toBe('90.00');
});

it('requires finance permission for a monetary dispute penalty and refuses mismatched incident evidence', function (): void {
    config(['delivery.financial.dispute_penalty_amount' => 50, 'delivery.trust.dispute_penalty' => 10]);
    $company = DeliveryCompany::factory()->create();
    $driver = DeliveryDriver::factory()->create(['company_id' => $company->id, 'trust_score' => 100]);
    $foreignDriver = DeliveryDriver::factory()->create(['trust_score' => 100]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'completed']);
    $dispute = Dispute::query()->create([
        'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'ticket_number' => 'QA-FINANCE-DISPUTE',
        'description' => 'Synthetic reviewed complaint', 'category' => 'other', 'status' => 'open',
    ]);
    expect(\Modules\Delivery\Services\DeliveryDisputeService::hasVerifiedParticipant($dispute))->toBeTrue();
    expect(fn () => app(\Modules\Delivery\Services\DriverTrustService::class)->applyDisputePenalty($foreignDriver, $dispute))
        ->toThrow(InvalidArgumentException::class);
    Livewire::test(ViewDeliveryDispute::class, ['record' => $dispute->id])
        ->callAction('start_review', data: ['reason' => 'Review actual evidence'])->assertHasNoActionErrors();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('Customer Support', 'web'));
    foreach (['platform_delivery_operations.view', 'platform_delivery_operations.update'] as $permission) {
        $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->actingAs($actor);
    Livewire::test(ViewDeliveryDispute::class, ['record' => $dispute->id])
        ->callAction('decide', data: ['resolution' => 'worker_penalty', 'reason' => 'Not authorized to post funds'])
        ->assertHasActionErrors();
    expect($dispute->fresh()->status)->toBe(DisputeStatus::UnderReview)
        ->and($driver->fresh()->trust_score)->toBe(100)
        ->and(DeliveryFinancialTransaction::query()->where('transaction_type', 'dispute_penalty_debit')->count())->toBe(0);
    foreach (['platform_finance.view', 'platform_finance.update'] as $permission) {
        $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->actingAs($actor->fresh());
    Livewire::test(ViewDeliveryDispute::class, ['record' => $dispute->id])
        ->callAction('decide', data: ['resolution' => 'worker_penalty', 'reason' => 'Verified participant and authorized decision'])
        ->assertHasNoActionErrors();
    expect($dispute->fresh()->status)->toBe(DisputeStatus::Resolved)
        ->and($driver->fresh()->trust_score)->toBe(90)
        ->and($foreignDriver->fresh()->trust_score)->toBe(100)
        ->and(DeliveryFinancialTransaction::query()->where('transaction_type', 'dispute_penalty_debit')->count())->toBe(1);
});

it('restores legacy dispute read access only from unique recorded assignment evidence', function (): void {
    $company = DeliveryCompany::factory()->create();
    $original = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    $replacement = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $original->id, 'status' => 'completed']);
    $order->assignmentAttempts()->create([
        'driver_id' => $original->id, 'attempt_no' => 1, 'status' => 'accepted',
        'offered_at' => now()->subDays(2), 'responded_at' => now()->subDays(2)->addMinute(), 'expires_at' => now()->subDays(2)->addMinutes(5),
    ]);
    // Historical fixture deliberately bypasses the new attribution observer.
    $legacy = Dispute::withoutEvents(fn () => Dispute::query()->create([
        'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'ticket_number' => 'QA-LEGACY-PROVEN',
        'description' => 'Historical dispute', 'category' => 'other', 'status' => 'open',
    ]));
    \Laravel\Sanctum\Sanctum::actingAs($original->user);
    $this->getJson('/api/v1/delivery/driver/disputes?perPage=1000')
        ->assertOk()->assertJsonPath('data.0.id', $legacy->id)
        ->assertJsonPath('summary.openCount', 1)->assertJsonPath('summary.totalCount', 1)
        ->assertJsonPath('meta.per_page', 50);
    expect($legacy->fresh()->delivery_incident_driver_id)->toBeNull()
        ->and(\Modules\Delivery\Services\DeliveryDisputeService::hasVerifiedParticipant($legacy))->toBeFalse();
    \Laravel\Sanctum\Sanctum::actingAs($replacement->user);
    $this->getJson('/api/v1/delivery/driver/disputes')->assertOk()->assertJsonCount(0, 'data');
    $order->assignmentAttempts()->create([
        'driver_id' => $replacement->id, 'attempt_no' => 2, 'status' => 'accepted',
        'offered_at' => now()->subDay(), 'responded_at' => now()->subDay()->addMinute(), 'expires_at' => now()->subDay()->addMinutes(5),
    ]);
    \Laravel\Sanctum\Sanctum::actingAs($original->user);
    $this->getJson('/api/v1/delivery/driver/disputes')->assertOk()->assertJsonCount(0, 'data');
});

it('links delivery support cases without permitting a second dispute resolution workflow', function (): void {
    $order = DeliveryOrder::factory()->create();
    $dispute = Dispute::query()->create([
        'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'ticket_number' => 'QA-CANONICAL-DISPUTE',
        'description' => 'Delivery complaint', 'category' => 'other', 'status' => 'open',
    ]);
    $case = \App\Models\SupportCase::query()->create([
        'case_number' => 'QA-LEGACY-MIRROR', 'kind' => 'complaint', 'priority' => 'normal',
        'booking_id' => $order->id, 'booking_type' => 'delivery_order',
        'reporter_id' => auth()->id(), 'reporter_role' => 'admin', 'category' => 'other',
        'description' => 'Historical imported mirror', 'status' => 'new',
        'legacy_type' => 'dispute', 'legacy_id' => $dispute->id,
    ]);
    Livewire::test(\App\Filament\Resources\SupportCases\Pages\ViewSupportCase::class, ['record' => $case->id])
        ->assertActionVisible('delivery_order')->assertActionVisible('canonical_delivery_dispute')
        ->assertDontSee('اعتماد الحل');
    expect(fn () => app(\App\Services\SupportCaseService::class)->resolve($case,
        \App\Enums\SupportCaseResolution::Refund, 'Forbidden alternate resolution', auth()->user()))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($dispute->fresh()->status)->toBe(DisputeStatus::Open)
        ->and($case->fresh()->status)->toBe(\App\Enums\SupportCaseStatus::New);
    Livewire::withoutLazyLoading()->test(\App\Filament\Resources\DeliveryOrders\RelationManagers\OrderSupportCasesRelationManager::class,
        ['ownerRecord' => $order, 'pageClass' => ViewDeliveryOrder::class])->assertCanSeeTableRecords([$case]);
});

it('exports the same scoped financial statement with readable evidence and safe CSV text', function (): void {
    $admin = auth()->user();
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'order_number' => 'QA-STATEMENT-ORDER']);
    $ledger = app(FinancialLedgerService::class);
    $account = $ledger->ensureAccount($company, 'SYP');
    $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 12.25, referenceType: DeliveryOrder::class,
        referenceId: $order->id, note: '=UNSAFE_FORMULA()', createdByUserId: $admin->id, currency: 'SYP');
    $ledger->ensureAccount($other, 'SYP');
    $ledger->recordTransaction($other, 'manual_adjustment_debit', 'debit', 99.99, note: 'FOREIGN-STATEMENT-FIXTURE', currency: 'SYP');
    $before = $account->fresh()->getRawOriginal();
    $page = Livewire::test(PlatformFinancialOperations::class)->set('focus', 'delivery')
        ->set('companyFilter', (string) $company->id)->set('deliveryCurrency', 'SYP')
        ->set('deliveryBusinessReference', $order->order_number)->set('deliveryActor', $admin->name);
    $data = $page->instance()->getViewData();
    expect($data['recentTransactions']->total())->toBe(1);
    $record = $data['recentTransactions']->items()[0];
    expect($data['transactionReferences'][$record->id]['label'])->toBe($order->order_number)
        ->and($data['transactionReferences'][$record->id]['url'])->toBe(DeliveryOrderResource::getUrl('view', ['record' => $order]));
    $response = $page->instance()->exportDeliveryStatement();
    ob_start();
    try {
        $response->sendContent();
        $csv = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    expect($csv)->toContain($order->order_number)->toContain("'=UNSAFE_FORMULA()")->not->toContain('FOREIGN-STATEMENT-FIXTURE')
        ->and($account->fresh()->getRawOriginal())->toBe($before)
        ->and(\Spatie\Activitylog\Models\Activity::query()->where('description', 'delivery_statement_exported')->count())->toBe(1);

    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('Accountant', 'web'));
    $viewer->givePermissionTo(Permission::findOrCreate('platform_finance.view', 'web'));
    $this->actingAs($viewer);
    $page = Livewire::test(PlatformFinancialOperations::class)->set('focus', 'delivery')->set('companyFilter', (string) $company->id);
    expect(PlatformFinancialOperations::canExportDeliveryStatement())->toBeFalse();
    expect(fn () => $page->instance()->exportDeliveryStatement())->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $viewer->givePermissionTo(Permission::findOrCreate('platform_finance.update', 'web'));
    expect(PlatformFinancialOperations::canExportDeliveryStatement())->toBeTrue();
    $viewer->revokePermissionTo('platform_finance.update');
    expect(fn () => $page->instance()->exportDeliveryStatement())->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('surfaces missing driver custody and company governance history without exposing other companies', function (): void {
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    $orphan = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => null,
        'status' => 'picked_up', 'picked_up_at' => now()->subHour()]);
    $terminal = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => null,
        'status' => 'completed', 'picked_up_at' => now()->subHour(), 'completed_at' => now()]);
    $foreign = DeliveryOrder::factory()->create(['company_id' => $other->id, 'driver_id' => null,
        'status' => 'picked_up', 'picked_up_at' => now()]);
    expect(\Modules\Delivery\Support\DeliveryOperationalAttention::unsafeCustody(DeliveryOrder::query())->whereKey($orphan->id)->exists())->toBeTrue()
        ->and(\Modules\Delivery\Support\DeliveryOperationalAttention::outstandingCustody(DeliveryOrder::query())->whereKey($terminal->id)->exists())->toBeFalse();
    $record = DeliveryCompanyResource::getEloquentQuery()->findOrFail($company->id);
    expect($record->custody_orders_count)->toBe(1);
    Livewire::test(\App\Filament\Resources\DeliveryOrders\Pages\ListDeliveryOrders::class)
        ->filterTable('company_id', $company->id)->filterTable('operation', 'custody')
        ->assertCanSeeTableRecords([$orphan])->assertCanNotSeeTableRecords([$terminal, $foreign]);
    $staff = $company->staff()->create(['user_id' => User::factory()->create()->id, 'role_key' => 'dispatcher', 'is_active' => true]);
    $foreignStaff = $other->staff()->create(['user_id' => User::factory()->create()->id, 'role_key' => 'dispatcher', 'is_active' => true]);
    Livewire::withoutLazyLoading()->test(\App\Filament\Resources\DeliveryCompanies\RelationManagers\CompanyStaffRelationManager::class, [
        'ownerRecord' => $company, 'pageClass' => \App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany::class,
    ])->assertCanSeeTableRecords([$staff])->assertCanNotSeeTableRecords([$foreignStaff]);
    $service = app(\Modules\Delivery\Services\DeliveryCompanyGovernanceService::class);
    $service->setDispatchPaused($company, true, 'Local governance fixture');
    $service->setDispatchPaused($other, true, 'Foreign governance fixture');
    $localActivity = $company->governanceActivities()->sole();
    $foreignActivity = $other->governanceActivities()->sole();
    Livewire::withoutLazyLoading()->test(\App\Filament\Resources\DeliveryCompanies\RelationManagers\CompanyGovernanceRelationManager::class, [
        'ownerRecord' => $company, 'pageClass' => \App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany::class,
    ])->assertCanSeeTableRecords([$localActivity])->assertCanNotSeeTableRecords([$foreignActivity]);
});

it('rolls back a collection if its audit write fails and permits a safe retry', function (): void {
    config(['delivery.pricing.default_currency' => 'SYP']);
    $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
    $ledger = app(FinancialLedgerService::class);
    $account = $ledger->ensureAccount($company, 'SYP');
    $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 100.25, currency: 'SYP');
    $intent = (string) Str::uuid();
    $actor = auth()->id();
    $fail = true;
    \Spatie\Activitylog\Models\Activity::creating(function ($activity) use (&$fail): void {
        if ($fail && $activity->description === 'delivery_settlement_recorded') {
            throw new RuntimeException('Synthetic settlement audit failure');
        }
    });
    $post = fn () => app(DeliveryCollectionService::class)->recordManualCollection(
        $company, '10.25', 'Rollback fixture', $actor, $intent, '100.25', 'SYP', 'QA-ISSUER:'.$intent, true
    );
    expect($post)->toThrow(RuntimeException::class, 'Synthetic settlement audit failure');
    expect($account->fresh()->current_balance)->toBe('100.25')
        ->and(DeliveryFinancialTransaction::query()->where('settlement_intent', $intent)->count())->toBe(0)
        ->and(\Spatie\Activitylog\Models\Activity::query()->where('description', 'delivery_settlement_recorded')->count())->toBe(0);
    $fail = false;
    $post();
    expect($account->fresh()->current_balance)->toBe('90.00')
        ->and(DeliveryFinancialTransaction::query()->where('settlement_intent', $intent)->count())->toBe(1);
});

it('rolls back a dispute decision when a penalty posting fails and applies a zero-floor penalty once', function (): void {
    config(['delivery.pricing.default_currency' => 'SYP', 'delivery.trust.dispute_penalty' => 10,
        'delivery.financial.dispute_penalty_amount' => 25]);
    $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
    $account = app(FinancialLedgerService::class)->ensureAccount($company, 'SYP');
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id, 'trust_score' => 0]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id,
        'status' => 'accepted', 'accepted_at' => now()]);
    $dispute = Dispute::query()->create(['booking_type' => 'delivery_order', 'booking_id' => $order->id,
        'ticket_number' => 'ADMIN-PENALTY-ROLLBACK', 'description' => 'Verified incident fixture',
        'category' => 'other', 'status' => 'open']);
    Livewire::test(ViewDeliveryDispute::class, ['record' => $dispute->getRouteKey()])
        ->callAction('start_review', data: ['reason' => 'Review evidence'])->assertHasNoActionErrors();
    $beforeMessages = $dispute->messages()->count();
    $fail = true;
    DeliveryFinancialTransaction::creating(function ($transaction) use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('Synthetic dispute ledger failure');
        }
    });
    $this->withoutExceptionHandling();
    $decide = fn () => Livewire::test(ViewDeliveryDispute::class, ['record' => $dispute->getRouteKey()])
        ->callAction('decide', data: ['resolution' => 'worker_penalty', 'reason' => 'Verified evidence']);
    expect($decide)->toThrow(RuntimeException::class, 'Synthetic dispute ledger failure');
    expect($dispute->fresh()->status)->toBe(DisputeStatus::UnderReview)
        ->and($driver->fresh()->trust_score)->toBe(0)
        ->and($driver->fresh()->open_disputes_count)->toBe(1)
        ->and($dispute->trustLogs()->count())->toBe(0)
        ->and($dispute->messages()->count())->toBe($beforeMessages)
        ->and($account->fresh()->current_balance)->toBe('0.00');
    $fail = false;
    $decide()->assertHasNoActionErrors()->assertActionHidden('decide');
    expect($dispute->fresh()->status)->toBe(DisputeStatus::Resolved)
        ->and($driver->fresh()->trust_score)->toBe(0)
        ->and($driver->fresh()->open_disputes_count)->toBe(0)
        ->and($dispute->trustLogs()->count())->toBe(1)
        ->and((int) $dispute->trustLogs()->sole()->score_delta)->toBe(0)
        ->and($account->fresh()->current_balance)->toBe('25.00');
});


it('intersects the selected delivery tab with explicit status and operational filters', function (): void {
    $company = DeliveryCompany::factory()->create();
    $stopped = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped']);
    $completed = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now()]);

    Livewire::test(\App\Filament\Resources\DeliveryOrders\Pages\ListDeliveryOrders::class)
        ->set('activeTab', 'attention')
        ->assertCanSeeTableRecords([$stopped])
        ->assertCanNotSeeTableRecords([$completed])
        ->filterTable('status', 'completed')
        ->assertCanNotSeeTableRecords([$stopped, $completed])
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$completed]);
});
