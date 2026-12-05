<?php

declare(strict_types=1);

use App\Filament\Company\Resources\DeliveryCompanySettings\DeliveryCompanySettingsResource;
use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use App\Filament\Company\Resources\DeliveryDrivers\Pages\ListDeliveryDrivers;
use App\Filament\Company\Resources\DeliveryDrivers\Pages\ViewDeliveryDriver;
use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Resources\DeliveryOrders\Pages\ListDeliveryOrders;
use App\Filament\Company\Resources\DeliveryOrders\Pages\ViewDeliveryOrder;
use App\Filament\Company\Support\DriverOperationalStatus;
use App\Filament\Company\Support\OperationalOrders;
use App\Filament\Company\Widgets\DeliveryAttentionWidget;
use App\Filament\Company\Widgets\DeliveryKpiStatsWidget;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Modules\Delivery\Database\Seeders\DeliveryPermissionsSeeder;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryReportService;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(DeliveryPermissionsSeeder::class);
    Filament::setCurrentPanel('company');
    Notification::fake();
    Queue::fake();
});

function workspaceCompany(): DeliveryCompany
{
    $company = DeliveryCompany::factory()->create();
    $company->owner->assignRole('delivery_company_admin');
    return $company;
}

it('renders a read-only company reconciliation result without exposing another company', function (): void {
    $company = workspaceCompany();
    $other = workspaceCompany();
    $this->actingAs($company->owner);
    $page = Livewire::test(\App\Filament\Company\Pages\DeliveryFinancialPage::class);
    $account = app(\Modules\Delivery\Services\FinancialLedgerService::class)->accountForCompany($company);
    $accountBefore = $account->fresh()->getRawOriginal();
    $transactionsBefore = \Modules\Delivery\Models\DeliveryFinancialTransaction::query()->count();
    $page->assertSet('reconciliation', null)->call('scanReconciliation')
        ->assertSet('reconciliation.total', 0);
    $local = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now(), 'delivery_fee' => '100.00']);
    $foreign = DeliveryOrder::factory()->create(['company_id' => $other->id, 'status' => 'completed', 'completed_at' => now(), 'delivery_fee' => '200.00']);
    $page->call('scanReconciliation')
        ->assertSet('reconciliation.total', 1)
        ->assertSet('reconciliation.counts.missing_fee', 1)
        ->assertSet('reconciliation.samples', [['code' => 'missing_fee', 'kind' => 'order', 'id' => $local->id]])
        ->assertSee(__('delivery_company.reconciliation.missing_fee'))
        ->assertDontSee('order #'.$foreign->id);
    expect($account->fresh()->getRawOriginal())->toBe($accountBefore)
        ->and(\Modules\Delivery\Models\DeliveryFinancialTransaction::query()->count())->toBe($transactionsBefore)
        ->and($local->fresh()->status)->toBe('completed')
        ->and($foreign->fresh()->status)->toBe('completed');
});

it('honors real dashboard URL filters and legacy company bookmarks', function (): void {
    $company = workspaceCompany();
    $other = workspaceCompany();
    $this->actingAs($company->owner);
    $stopped = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped']);
    $active = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'searching_for_driver']);
    $completed = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now()]);
    $foreign = DeliveryOrder::factory()->create(['company_id' => $other->id, 'status' => 'stopped']);
    foreach (['tab' => 'attention', 'activeTab' => 'attention'] as $parameter => $value) {
        $this->get(DeliveryOrderResource::getUrl('index', [$parameter => $value], panel: 'company'))
            ->assertSuccessful()->assertSeeText($stopped->order_number)
            ->assertDontSeeText($active->order_number)->assertDontSeeText($completed->order_number)
            ->assertDontSeeText($foreign->order_number);
    }
    $this->get(DeliveryOrderResource::getUrl('index', ['tab' => 'completed_today'], panel: 'company'))
        ->assertSuccessful()->assertSeeText($completed->order_number)->assertDontSeeText($stopped->order_number);
    $available = DeliveryDriver::factory()->create(['company_id' => $company->id, 'first_name' => 'Available URL fixture', 'availability_status' => 'available']);
    $offline = DeliveryDriver::factory()->create(['company_id' => $company->id, 'first_name' => 'Offline URL fixture', 'availability_status' => 'offline']);
    $foreignDriver = DeliveryDriver::factory()->create(['company_id' => $other->id, 'first_name' => 'Foreign URL fixture', 'availability_status' => 'available']);
    foreach (['filters', 'tableFilters'] as $parameter) {
        $this->get(DeliveryDriverResource::getUrl('index', [$parameter => ['effective_status' => ['value' => 'available']]], panel: 'company'))
            ->assertSuccessful()->assertSeeText($available->first_name)
            ->assertDontSeeText($offline->first_name)->assertDontSeeText($foreignDriver->first_name);
    }
});

it('uses the same scoped attention predicates for the queue and order tabs without per-row reads', function (): void {
    $company = workspaceCompany();
    $other = workspaceCompany();
    $this->actingAs($company->owner);
    $driver = DeliveryDriver::factory()->create(['company_id' => $company->id, 'last_seen_at' => now()->subHour()]);
    $stopped = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped', 'stopped_at' => now()]);
    $custody = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'picked_up', 'picked_up_at' => now()]);
    $driver->update(['is_suspended' => true, 'suspension_reason' => 'compliance']);
    $late = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'waiting_merchant_ready', 'estimated_ready_at' => now()->subMinutes(5)]);
    $normal = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'new']);
    $completed = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now()]);
    $returned = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'returned_to_merchant', 'returned_to_merchant_at' => now()]);
    $foreign = DeliveryOrder::factory()->create(['company_id' => $other->id, 'status' => 'stopped']);
    $rows = OperationalOrders::query(DeliveryOrderResource::getEloquentQuery(), 'attention')->orderBy('attention_priority')->get();
    expect($rows->modelKeys())->toBe([$custody->id, $stopped->id, $late->id]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $reasons = $rows->map(fn ($order) => OperationalOrders::reason($order))->all();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($reasons)->toBe([
        __('delivery_company.workspace.custody_escalation'),
        __('delivery_company.workspace.dispatch_stopped'),
        __('delivery_company.workspace.preparation_overdue'),
    ])->and($queries)->toBe([]);
    Livewire::withoutLazyLoading()->test(DeliveryKpiStatsWidget::class)->assertSee(__('delivery_company.workspace.company_operational'));
    Livewire::withoutLazyLoading()->test(DeliveryAttentionWidget::class)
        ->assertCanSeeTableRecords([$custody, $stopped, $late])
        ->assertCanNotSeeTableRecords([$normal, $foreign, $completed, $returned]);
    Livewire::test(ListDeliveryOrders::class, ['activeTab' => 'attention'])
        ->assertCanSeeTableRecords([$custody, $stopped, $late])->assertCanNotSeeTableRecords([$normal, $foreign])
        ->set('activeTab', 'history')->assertCanSeeTableRecords([$completed, $returned])->assertCanNotSeeTableRecords([$normal, $stopped])
        ->set('activeTab', 'completed_today')->assertCanSeeTableRecords([$completed])->assertCanNotSeeTableRecords([$returned]);
});

it('keeps effective driver status, filters, and report counts consistent', function (): void {
    $company = workspaceCompany();
    $other = workspaceCompany();
    $this->actingAs($company->owner);
    $available = DeliveryDriver::factory()->create(['company_id' => $company->id]);
    $busy = DeliveryDriver::factory()->create(['company_id' => $company->id, 'availability_status' => 'available']);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $busy->id, 'status' => 'accepted', 'accepted_at' => now()]);
    $inactive = DeliveryDriver::factory()->create(['company_id' => $company->id]);
    $inactive->user->update(['is_active' => false]);
    $restricted = DeliveryDriver::factory()->create(['company_id' => $company->id, 'is_suspended' => true, 'suspension_reason' => 'compliance']);
    $offline = DeliveryDriver::factory()->create(['company_id' => $company->id, 'availability_status' => 'busy']);
    $foreign = DeliveryDriver::factory()->create(['company_id' => $other->id]);
    $rows = DeliveryDriverResource::getEloquentQuery()->get()->keyBy('id');
    expect(DriverOperationalStatus::state($rows[$available->id]))->toBe('available')
        ->and(DriverOperationalStatus::state($rows[$busy->id]))->toBe('busy')
        ->and(DriverOperationalStatus::state($rows[$inactive->id]))->toBe('inactive')
        ->and(DriverOperationalStatus::state($rows[$restricted->id]))->toBe('restricted')
        ->and(DriverOperationalStatus::state($rows[$offline->id]))->toBe('offline')
        ->and(DriverOperationalStatus::activeOrder($rows[$busy->id])->id)->toBe($order->id);
    $component = Livewire::test(ListDeliveryDrivers::class)->filterTable('effective_status', 'available')
        ->assertCanSeeTableRecords([$available])->assertCanNotSeeTableRecords([$busy, $inactive, $restricted, $offline, $foreign]);
    $component->filterTable('effective_status', 'busy')->assertCanSeeTableRecords([$busy])->assertCanNotSeeTableRecords([$available]);
    $report = app(DeliveryReportService::class)->summary($company, 7)['driverAvailability'];
    expect($report)->toBe(['available' => 1, 'busy' => 1, 'offline' => 1, 'suspended' => 1, 'inactive' => 1, 'total' => 5]);
    $company->update(['is_suspended' => true, 'suspension_reason' => 'financial']);
    $rows = DeliveryDriverResource::getEloquentQuery()->get()->keyBy('id');
    expect(DriverOperationalStatus::state($rows[$busy->id]))->toBe('restricted')
        ->and(DriverOperationalStatus::completionDescription($rows[$busy->id]))->toBe(__('delivery_company.workspace.completion_only'))
        ->and(DriverOperationalStatus::completionDescription($rows[$restricted->id]))->toBeNull();
    Livewire::withoutLazyLoading()->test(DeliveryKpiStatsWidget::class)->assertSee(__('delivery_company.workspace.recovery_status'));
});

it('reuses order and driver actions and keeps custody restrictions in the actual panel', function (): void {
    $company = workspaceCompany();
    $this->actingAs($company->owner);
    $stopped = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped']);
    $second = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'stopped']);
    Livewire::test(ListDeliveryOrders::class, ['activeTab' => 'attention'])
        ->callAction(TestAction::make('cancel')->table($stopped), data: ['cancel_reason' => 'Synthetic cancellation'])
        ->assertNotified();
    expect($stopped->fresh()->status)->toBe('cancelled');
    Livewire::test(ViewDeliveryOrder::class, ['record' => $second->id])
        ->callAction('cancel', data: ['cancel_reason' => 'Synthetic detail cancellation'])->assertNotified();
    expect($second->fresh()->status)->toBe('cancelled');
    $driver = DeliveryDriver::factory()->create(['company_id' => $company->id]);
    $custody = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'picked_up', 'picked_up_at' => now()]);
    Livewire::test(ViewDeliveryOrder::class, ['record' => $custody->id])->assertActionHidden('cancel')->assertActionHidden('recover_assignment');
    Livewire::test(ViewDeliveryDriver::class, ['record' => $driver->id])->assertActionHidden('suspend')->assertActionHidden('deactivate');
    $idle = DeliveryDriver::factory()->create(['company_id' => $company->id]);
    Livewire::test(ListDeliveryDrivers::class)->callAction(TestAction::make('suspend')->table($idle), data: ['reason' => 'Manual review'])->assertNotified();
    expect($idle->fresh()->is_suspended)->toBeTrue();
    Livewire::test(ViewDeliveryDriver::class, ['record' => $idle->id])->callAction('unsuspend')->assertNotified();
    expect($idle->fresh()->is_suspended)->toBeFalse();
    expect(DeliveryCompanySettingsResource::getNavigationUrl())->toBe(DeliveryCompanySettingsResource::getUrl('edit', ['record' => $company], panel: 'company'));
});
