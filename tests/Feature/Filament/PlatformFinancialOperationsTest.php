<?php

declare(strict_types=1);

use App\Filament\Pages\PlatformFinancialOperations;
use App\Models\RestaurantFinancialSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Enums\SmCommissionType;
use Modules\Supermarket\Models\SmCommissionRule;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmStore;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $role = Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole($role);
    $this->actingAs($admin);
});

it('renders platform financial operations from backend source-of-truth values', function (): void {
    RestaurantFinancialSetting::query()->create([
        'commission_type' => 'percent',
        'commission_value' => 12.5,
    ]);

    Order::factory()->create([
        'status' => 'completed',
        'subtotal' => 1000,
        'discount_amount' => 0,
        'service_fee' => 50,
        'total_amount' => 1050,
        'completed_at' => now(),
    ]);

    $store = SmStore::factory()->create();
    SmCommissionRule::query()->create([
        'store_id' => $store->id,
        'commission_type' => SmCommissionType::Percentage->value,
        'value' => 10,
        'is_active' => true,
        'is_default' => true,
    ]);

    $smOrder = SmOrder::factory()->create([
        'store_id' => $store->id,
        'status' => 'completed',
        'subtotal' => 2000,
        'discount_amount' => 0,
        'service_fee' => 100,
        'total_amount' => 2100,
    ])->refresh();

    $company = DeliveryCompany::factory()->create(['name' => 'Finance Delivery']);
    $account = DeliveryFinancialAccount::query()->create([
        'owner_type' => DeliveryCompany::class,
        'owner_id' => $company->id,
        'currency' => 'SYP',
        'current_balance' => 300,
        'financial_limit' => 1000,
        'is_suspended' => false,
    ]);

    DeliveryFinancialTransaction::query()->create([
        'account_id' => $account->id,
        'transaction_type' => 'order_fee_debit',
        'direction' => 'debit',
        'amount' => 500,
        'balance_before' => 0,
        'balance_after' => 500,
        'note' => 'test debit',
    ]);
    DeliveryFinancialTransaction::query()->create([
        'account_id' => $account->id,
        'transaction_type' => 'collection_credit',
        'direction' => 'credit',
        'amount' => 200,
        'balance_before' => 500,
        'balance_after' => 300,
        'note' => 'test credit',
    ]);

    $page = Livewire::test(PlatformFinancialOperations::class)->set('focus', 'merchants');
    $data = $page->instance()->getViewData();

    expect($data['restaurant']['customer_total'])->toBe(1050.0)
        ->and($data['restaurant']['service_fees'])->toBe(50.0)
        ->and($data['restaurant']['commission'])->toBe(125.0)
        ->and($data['restaurant']['merchant_net'])->toBe(875.0)
        ->and($data['restaurant']['platform_net'])->toBe(175.0)
        ->and($data['restaurant']['unsnapshotted'])->toBe(0)
        ->and($data['restaurant']['commission_setting_type'])->toBe('نسبة مئوية')
        ->and($data['restaurant']['commission_setting_value'])->toBe(12.5)
        ->and($data['restaurant']['settlement_status'])->toContain('snapshot')
        ->and($data['supermarket']['commission'])->toBe(200.0)
        ->and($data['supermarket']['store_net'])->toBe(1800.0)
        ->and($data['supermarket']['unsnapshotted'])->toBe(0)
        ->and((float) $smOrder->commission_amount)->toBe(200.0);
    expect(array_keys($data))->not->toContain('delivery', 'customerPayments');

    $page->set('focus', 'delivery')->assertHasNoErrors();
    $data = $page->instance()->getViewData();
    expect(array_keys($data))->not->toContain('restaurant', 'supermarket', 'customerPayments');
    expect($data['delivery'][0]['currency'])->toBe('SYP')
        ->and($data['delivery'][0]['owner_type'])->toBe(DeliveryCompany::class)
        ->and((float) $data['delivery'][0]['debits'])->toBe(500.0)
        ->and((float) $data['delivery'][0]['credits'])->toBe(200.0)
        ->and((float) $data['delivery'][0]['balance'])->toBe(300.0);

    $this->get(PlatformFinancialOperations::getUrl(['focus' => 'merchants'], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('العمليات المالية للمنصة')
        ->assertSee('إعداد العمولة الحالي للطلبات الجديدة')
        ->assertSee('نسبة مئوية / 12.50')
        ->assertDontSee('Finance Delivery');
    $this->get(PlatformFinancialOperations::getUrl(['focus' => 'delivery'], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('Finance Delivery')
        ->assertDontSee('إعداد العمولة الحالي للطلبات الجديدة');

    $page->set('focus', 'payments')->assertHasNoErrors();
    $data = $page->instance()->getViewData();
    expect($data)->toHaveKey('customerPayments');
    expect(array_keys($data))->not->toContain('delivery', 'restaurant', 'supermarket');
});

it('keeps reconciliation read-only and separates matched amounts by currency', function (): void {
    $account = str_repeat('a', 64);
    foreach ([
        [101, 1, 2, '100.00', 'matched'],
        [102, 2, 2, '25.00', 'matched'],
        [103, 1, 1, '5.20', 'matched'],
        [104, 2, 2, '15.00', 'unmatched'],
        [105, 1, 1, '2.00', 'conflict'],
    ] as [$id, $type, $currency, $amount, $state]) {
        DB::table('customer_payment_provider_transactions')->insert([
            'provider_account' => $account, 'tran_id' => $id, 'bill_no' => 'fixture-bill-'.$id,
            'tran_type_id' => $type, 'currency_id' => $currency, 'amount' => $amount, 'state' => $state,
            'exception_code' => $state === 'matched' ? null : 'TEST_REVIEW',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $page = Livewire::test(PlatformFinancialOperations::class);
    $report = $page->instance()->getViewData()['customerPayments']['reconciliation'];
    $byCurrency = collect($report['totals'])->keyBy('currency');
    expect($report['unmatched'])->toBe(1)->and($report['conflicts'])->toBe(1)
        ->and((string) $byCurrency['SYP']['collected'])->toEqual('100')
        ->and((string) $byCurrency['SYP']['refunded'])->toEqual('25')
        ->and((string) $byCurrency['USD']['collected'])->toEqual('5.2')
        ->and($byCurrency['USD']['refunded'])->toBe('0.00')
        ->and($report['cases'])->toHaveCount(2);
    $this->get(PlatformFinancialOperations::getUrl([], isAbsolute: false))
        ->assertSuccessful()->assertSee('مطابقة معاملات شام كاش')->assertSee('TEST_REVIEW');
    $this->actingAs(User::factory()->create());
    expect(PlatformFinancialOperations::canAccess())->toBeFalse();
    expect(DB::table('customer_payment_provider_transactions')->count())->toBe(5);
});

it('permits only finance editors to recheck existing evidence and audits the unresolved result', function (): void {
    $id = DB::table('customer_payment_provider_transactions')->insertGetId([
        'provider_account' => str_repeat('c', 64), 'tran_id' => 901,
        'bill_no' => 'unmapped-test-bill', 'tran_type_id' => 2,
        'currency_id' => 2, 'amount' => '55.00', 'state' => 'unmatched',
        'exception_code' => 'REFUND_TRANSACTION_NOT_MAPPED', 'created_at' => now(), 'updated_at' => now(),
    ]);
    \Illuminate\Support\Facades\Http::fake();
    Livewire::test(PlatformFinancialOperations::class)
        ->set('reviewReference', 'FIN-TEST-901')
        ->call('reviewPaymentException', 'transaction', (string) $id)
        ->assertHasNoErrors();
    $case = DB::table('customer_payment_provider_transactions')->where('id', $id)->first();
    expect($case->state)->toBe('unmatched')->and($case->refund_id)->toBeNull()
        ->and($case->amount)->toEqual(55);
    $audit = \Spatie\Activitylog\Models\Activity::query()
        ->where('log_name', 'customer_payment_reconciliation')->sole();
    expect($audit->properties['financeReference'])->toBe('FIN-TEST-901')
        ->and($audit->properties['resolved'])->toBeFalse()
        ->and((int) $audit->causer_id)->toBe((int) auth()->id());
    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('Accountant', 'web'));
    $viewer->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('platform_finance.view', 'web'));
    $this->actingAs($viewer);
    expect(PlatformFinancialOperations::canAccess())->toBeTrue()
        ->and(PlatformFinancialOperations::canReviewPaymentExceptions())->toBeFalse();
    Livewire::test(PlatformFinancialOperations::class)
        ->set('reviewReference', 'FIN-TEST-DENIED')
        ->call('reviewPaymentException', 'transaction', (string) $id)
        ->assertForbidden();
    expect(\Spatie\Activitylog\Models\Activity::query()->where('log_name', 'customer_payment_reconciliation')->count())->toBe(1);
    \Illuminate\Support\Facades\Http::assertNothingSent();
});


it('queries only the selected financial domain and keeps historical delivery deep links functional', function (): void {
    $page = Livewire::test(PlatformFinancialOperations::class)->instance();

    foreach (['payments', 'merchants', 'delivery'] as $focus) {
        $page->focus = $focus;
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $page->getViewData();
            $sql = strtolower(implode("\n", array_column(DB::getQueryLog(), 'query')));
        } finally {
            DB::disableQueryLog();
        }

        if ($focus === 'payments') {
            expect($sql)->toContain('customer_payment_checkouts')
                ->not->toContain('delivery_financial_accounts', 'sm_orders', '"orders"');
        } elseif ($focus === 'merchants') {
            expect($sql)->toContain('sm_orders', 'orders')
                ->not->toContain('delivery_financial_accounts', 'customer_payment_checkouts');
        } else {
            expect($sql)->toContain('delivery_financial_accounts')
                ->not->toContain('customer_payment_checkouts', 'sm_orders');
        }
    }

    $company = DeliveryCompany::factory()->create();
    $this->get(PlatformFinancialOperations::getUrl(['company' => $company->id], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('ماليات التوصيل')
        ->assertDontSee('مطابقة معاملات شام كاش');
});
