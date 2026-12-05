<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Modules\Delivery\Jobs\DispatchDeliveryOrderJob;
use Modules\Delivery\Jobs\ExpireAssignmentAttemptJob;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DriverDispatchService;

it('recovers a lost dispatch and expired offer without executing any queued job', function (): void {
    Queue::fake();
    config(['delivery.dispatch.offer_timeout_seconds' => 60]);
    $company = DeliveryCompany::factory()->create();
    $first = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    $order = DeliveryOrder::factory()->create([
        'company_id' => $company->id, 'driver_id' => null, 'status' => 'searching_for_driver',
        'source_type' => null, 'source_id' => null,
    ]);

    $this->artisan('delivery:recover-dispatch')->assertSuccessful();
    $firstAttempt = $order->assignmentAttempts()->sole();
    expect((int) $firstAttempt->driver_id)->toBe($first->id)
        ->and($order->fresh()->status)->toBe('offered');

    $this->artisan('delivery:recover-dispatch')->assertSuccessful();
    expect($order->assignmentAttempts()->count())->toBe(1);

    $second = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    $this->travel(61)->seconds();
    $this->artisan('delivery:recover-dispatch')->assertSuccessful();
    expect($firstAttempt->fresh()->status)->toBe('timed_out')
        ->and($order->assignmentAttempts()->where('status', 'open')->count())->toBe(1)
        ->and((int) $order->assignmentAttempts()->where('status', 'open')->sole()->driver_id)->toBe($second->id);

    Queue::assertNotPushed(DispatchDeliveryOrderJob::class);
    Queue::assertNotPushed(ExpireAssignmentAttemptJob::class);
});

it('does not accelerate retries when queued and scheduled dispatch paths overlap', function (): void {
    Queue::fake();
    config([
        'delivery.dispatch.no_candidate_retry_seconds' => 60,
        'delivery.dispatch.max_no_candidate_retries' => 1,
    ]);
    $company = DeliveryCompany::factory()->create();
    $order = DeliveryOrder::factory()->create([
        'company_id' => $company->id, 'driver_id' => null, 'status' => 'searching_for_driver',
        'source_type' => null, 'source_id' => null,
    ]);

    $this->artisan('delivery:recover-dispatch')->assertSuccessful();
    expect($order->fresh()->status)->toBe('searching_for_driver');
    $count = $order->events()->count();

    // A stale queued fast-path invocation may run after the recovery command.
    app(DriverDispatchService::class)->dispatchByOrderId($order->id);
    $this->artisan('delivery:recover-dispatch')->assertSuccessful();
    expect($order->events()->count())->toBe($count)
        ->and($order->fresh()->status)->toBe('searching_for_driver');

    $this->travel(60)->seconds();
    $this->artisan('delivery:recover-dispatch')->assertSuccessful();
    expect($order->fresh()->status)->toBe('stopped');
    Queue::assertNotPushed(DispatchDeliveryOrderJob::class);
});
