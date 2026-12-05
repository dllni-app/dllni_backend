<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Services\DeliveryReconciliationService;
use Modules\Delivery\Services\DeliveryReportService;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

it('recovers an assigned order before pickup and rejects recovery after pickup', function (): void {
    Notification::fake();
    Queue::fake();
    $company = DeliveryCompany::factory()->create();
    $role = Role::findOrCreate('delivery_company_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('delivery_orders.update', 'web'));
    $company->owner->assignRole($role);
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'accepted', 'accepted_at' => now()]);
    $service = app(DeliveryOrderService::class);
    $accepted = $order->accepted_at->toIso8601String();
    $recovered = $service->recoverAssignment($order, $company->owner_user_id, $driver->id, $accepted, 'Driver unavailable before pickup');
    expect($recovered->driver_id)->toBeNull()->and($recovered->status)->toBe('searching_for_driver');
    expect($recovered->events()->where('payload->action', 'RECOVER_ASSIGNMENT')->count())->toBe(1);
    expect($driver->fresh()->availability_status)->toBe('available');
    expect(fn () => $service->recoverAssignment($order, $company->owner_user_id, $driver->id, $accepted, 'Stale request'))->toThrow(InvalidArgumentException::class);
    $inCustody = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'picked_up', 'accepted_at' => now(), 'picked_up_at' => now()]);
    expect(fn () => $service->recoverAssignment($inCustody, $company->owner_user_id, $driver->id, $inCustody->accepted_at->toIso8601String(), 'Unsafe handover'))->toThrow(InvalidArgumentException::class);
});

it('preserves custody confirmed by the supermarket before courier pickup confirmation', function (): void {
    Notification::fake();
    Queue::fake();
    $company = DeliveryCompany::factory()->create();
    $role = Role::findOrCreate('delivery_company_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('delivery_orders.update', 'web'));
    $company->owner->assignRole($role);
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    $source = \Database\Factories\SmOrderFactory::new()->create(['status' => 'ready_for_pickup', 'store_handover_confirmed_at' => now()]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'source_type' => 'supermarket_order', 'source_id' => $source->id, 'status' => 'accepted', 'accepted_at' => now()]);
    $service = app(DeliveryOrderService::class);
    expect($service->canRecoverAssignment($order))->toBeFalse();
    expect(fn () => $service->recoverAssignment($order, $company->owner_user_id, $driver->id, $order->accepted_at->toIso8601String(), 'Unsafe recovery'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->cancel($order, 'Unsafe cancellation', $company->owner_user_id))->toThrow(InvalidArgumentException::class);
    expect($order->fresh()->driver_id)->toBe($driver->id);
});

it('reports only scoped missing delivery postings without changing the ledger', function (): void {
    $company = DeliveryCompany::factory()->create();
    $other = DeliveryCompany::factory()->create();
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'status' => 'completed', 'completed_at' => now(), 'delivery_fee' => '100.00']);
    DeliveryOrder::factory()->create(['company_id' => $other->id, 'status' => 'completed', 'completed_at' => now(), 'delivery_fee' => '200.00']);
    $before = \Modules\Delivery\Models\DeliveryFinancialTransaction::query()->count();
    $report = app(DeliveryReconciliationService::class)->scan($company);
    expect($report['counts']['missing_fee'])->toBe(1)->and($report['samples'][0]['id'])->toBe($order->id);
    expect(\Modules\Delivery\Models\DeliveryFinancialTransaction::query()->count())->toBe($before);
});

it('permits restricted drivers to reconnect for existing custody without permitting new work', function (): void {
    $company = DeliveryCompany::factory()->create(['is_suspended' => true, 'suspension_reason' => 'financial']);
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    $driver->user->update(['phone' => '+963900001003']);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id, 'status' => 'picked_up', 'accepted_at' => now(), 'picked_up_at' => now()]);
    $login = $this->postJson('/api/v1/delivery/driver/auth/login', ['phone' => $driver->user->phone, 'password' => 'password'])
        ->assertOk()->assertJsonPath('data.driver.completionOnly', true);
    $token = $login->json('token');
    $this->withToken($token)->getJson('/api/v1/delivery/driver/orders/current')->assertOk()->assertJsonPath('data.id', $order->id);
    $this->withToken($token)->postJson('/api/v1/delivery/driver/auth/logout')->assertStatus(409);
    $this->withToken($token)->patchJson('/api/v1/delivery/driver/availability', ['availabilityStatus' => 'available'])->assertStatus(409);
    $order->update(['status' => 'completed']);
    $this->withToken($token)->postJson('/api/v1/delivery/driver/auth/logout')->assertOk();
    expect($driver->user->tokens()->count())->toBe(0);
});

it('deduplicates and resolves derived delivery alerts without changing orders', function (): void {
    $order = DeliveryOrder::factory()->create(['status' => 'stopped', 'stopped_at' => now(), 'stop_reason' => 'No drivers']);
    $generator = app(\App\Services\DeliverySystemAlertGenerator::class);
    $generator->handle();
    $generator->handle();
    $query = \App\Models\SystemAlert::query()->where('booking_type', 'delivery_order')->where('booking_id', $order->id)->where('alert_type', 'delivery_dispatch_exhausted');
    expect((clone $query)->count())->toBe(1);
    expect($order->fresh()->status)->toBe('stopped');
    $order->update(['status' => 'searching_for_driver']);
    $generator->handle();
    expect((clone $query)->where('status', 'resolved')->count())->toBe(1);
});
