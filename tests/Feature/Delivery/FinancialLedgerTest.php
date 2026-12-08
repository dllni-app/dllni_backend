<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Modules\Delivery\Enums\DeliveryFinancialTransactionType;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Enums\DeliverySuspensionReason;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryDriverLocation;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Notifications\DeliveryCanonicalNotification;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Services\DriverDispatchService;
use Modules\Delivery\Services\FinancialLedgerService;
use Modules\Delivery\Services\FinancialSuspensionService;

function ledgerOrderPayload(): array
{
    return [
        'customerName' => 'Ledger Customer',
        'customerPhone' => '+963900000099',
        'pickupAddress' => 'Pickup Street',
        'pickupLatitude' => 33.5138,
        'pickupLongitude' => 36.2765,
        'dropoffAddress' => 'Dropoff Street',
        'dropoffLatitude' => 33.5200,
        'dropoffLongitude' => 36.2900,
    ];
}

function createLedgerDriver(DeliveryCompany $company): DeliveryDriver
{
    $driver = DeliveryDriver::factory()->available()->create([
        'company_id' => $company->id,
    ]);

    DeliveryDriverLocation::query()->create([
        'driver_id' => $driver->id,
        'latitude' => 33.5140,
        'longitude' => 36.2767,
        'accuracy' => 5,
        'speed' => 0,
        'heading' => 0,
        'recorded_at' => now(),
    ]);

    return $driver->fresh();
}

function runOrderToDelivered(DeliveryCompany $company, DeliveryDriver $driver): DeliveryOrder
{
    $order = createLinkedDeliveryFixture($company, ledgerOrderPayload());
    app(DriverDispatchService::class)->dispatchByOrderId($order->id);
    $attempt = $order->assignmentAttempts()->firstOrFail();

    Laravel\Sanctum\Sanctum::actingAs($driver->user);
    test()->postJson("/api/v1/delivery/driver/offers/{$attempt->id}/accept")->assertOk();
    test()->postJson("/api/v1/delivery/driver/orders/{$order->id}/start")->assertOk();
    test()->postJson("/api/v1/delivery/driver/orders/{$order->id}/pickup")->assertOk();
    test()->postJson("/api/v1/delivery/driver/orders/{$order->id}/deliver")->assertOk();

    return $order->fresh();
}

it('records an order fee debit when an order is completed', function (): void {
    Notification::fake();

    $company = DeliveryCompany::factory()->create(['financial_limit' => 100000]);
    $driver = createLedgerDriver($company);
    app(FinancialLedgerService::class)->accountForCompany($company);

    $order = runOrderToDelivered($company, $driver);

    expect($order->status)->toBe(DeliveryOrderStatus::Completed->value);
    expect($order->completed_at)->not->toBeNull();

    $this->assertDatabaseHas('delivery_financial_transactions', [
        'transaction_type' => DeliveryFinancialTransactionType::OrderFeeDebit->value,
        'reference_type' => DeliveryOrder::class,
        'reference_id' => $order->id,
        'direction' => 'debit',
        'amount' => $order->delivery_fee,
    ]);

    $account = app(FinancialLedgerService::class)->accountForCompany($company);
    expect((float) $account->current_balance)->toBe((float) $order->delivery_fee);

    Notification::assertSentTo($company->owner, DeliveryCanonicalNotification::class);
});

it('does not duplicate order fee debits for the same order', function (): void {
    $company = DeliveryCompany::factory()->create();
    $driver = createLedgerDriver($company);
    $order = runOrderToDelivered($company, $driver);

    app(FinancialLedgerService::class)->recordOrderFeeDebit($order->fresh());

    expect(DeliveryFinancialTransaction::query()
        ->where('reference_type', DeliveryOrder::class)
        ->where('reference_id', $order->id)
        ->where('transaction_type', DeliveryFinancialTransactionType::OrderFeeDebit->value)
        ->count())->toBe(1);
});

it('financially suspends a company when due balance reaches the limit', function (): void {
    Notification::fake();

    $company = DeliveryCompany::factory()->create(['financial_limit' => 10]);
    $driver = createLedgerDriver($company);
    $account = app(FinancialLedgerService::class)->accountForCompany($company);

    $order = runOrderToDelivered($company, $driver);

    expect((float) $order->delivery_fee)->toBeGreaterThan(10);

    $company->refresh();
    $account->refresh();
    $driver->refresh();

    expect($company->is_suspended)->toBeTrue();
    expect($company->suspension_reason)->toBe(DeliverySuspensionReason::Financial->value);
    expect($account->is_suspended)->toBeTrue();
    expect($driver->is_suspended)->toBeFalse();
    expect($driver->availability_status)->toBe('offline');

    Notification::assertSentTo($company->owner, DeliveryCanonicalNotification::class);
});

it('preserves existing custody when a company reaches its financial limit', function (): void {
    Notification::fake();
    \Illuminate\Support\Facades\Queue::fake();
    $company = DeliveryCompany::factory()->create(['financial_limit' => 10]);
    $active = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    $manual = DeliveryDriver::factory()->create(['company_id' => $company->id, 'is_suspended' => true, 'suspension_reason' => 'compliance', 'availability_status' => 'offline']);
    $idle = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $active->id, 'status' => 'picked_up', 'accepted_at' => now()->subMinutes(20), 'started_at' => now()->subMinutes(15), 'picked_up_at' => now()->subMinutes(5)]);
    $account = app(FinancialLedgerService::class)->accountForCompany($company);
    app(FinancialLedgerService::class)->recordTransaction($company, 'order_fee_debit', 'debit', 15);
    app(FinancialSuspensionService::class)->evaluateCompanyAccount($account->fresh(), $company);
    expect($active->fresh()->is_suspended)->toBeFalse()->and($active->fresh()->availability_status)->toBe('busy');
    expect($manual->fresh()->suspension_reason)->toBe('compliance');
    \Laravel\Sanctum\Sanctum::actingAs($active->user);
    $this->getJson('/api/v1/delivery/driver/me')->assertOk()->assertJsonPath('data.completionOnly', true);
    $this->getJson('/api/v1/delivery/driver/orders/current')->assertOk()->assertJsonPath('data.id', $order->id);
    $this->patchJson('/api/v1/delivery/driver/availability', ['availabilityStatus' => 'available'])->assertStatus(409);
    $this->postJson("/api/v1/delivery/driver/orders/{$order->id}/deliver")->assertOk();
    expect($order->fresh()->status)->toBe('completed')->and($active->fresh()->availability_status)->toBe('offline');
    \Laravel\Sanctum\Sanctum::actingAs($idle->user);
    $this->getJson('/api/v1/delivery/driver/me')->assertForbidden();
    expect($manual->fresh()->suspension_reason)->toBe('compliance');
});

it('reactivates a financially suspended company when balance drops below the limit', function (): void {
    Notification::fake();

    $company = DeliveryCompany::factory()->create(['financial_limit' => 10]);
    $account = app(FinancialLedgerService::class)->accountForCompany($company);

    app(FinancialLedgerService::class)->recordTransaction(
        owner: $company,
        transactionType: DeliveryFinancialTransactionType::OrderFeeDebit->value,
        direction: 'debit',
        amount: 15,
    );

    app(FinancialSuspensionService::class)->evaluateCompanyAccount($account->fresh(), $company->fresh());
    expect($company->fresh()->is_suspended)->toBeTrue();

    $admin = \App\Models\User::factory()->create();
    $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
    app(\Modules\Delivery\Services\DeliveryCollectionService::class)->recordManualCollection(
        $company, '10.00', 'Manual collection', $admin->id, (string) \Illuminate\Support\Str::uuid(),
        '15.00', (string) config('delivery.pricing.default_currency', 'SYP'), 'QA-ISSUER:REACTIVATION-1', true
    );

    app(FinancialSuspensionService::class)->evaluateCompanyAccount($account->fresh(), $company->fresh());

    $company->refresh();
    $account->refresh();

    expect($company->is_suspended)->toBeFalse();
    expect($account->is_suspended)->toBeFalse();
});
