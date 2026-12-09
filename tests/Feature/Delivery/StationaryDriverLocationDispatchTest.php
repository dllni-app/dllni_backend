<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryDriverLocation;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Services\DriverDispatchService;

it('keeps a stationary driver eligible when identical coordinates arrive as fresh updates', function (): void {
    Queue::fake();
    config([
        'delivery.dispatch.stale_location_minutes' => 5,
        'delivery.dispatch.initial_search_radius_km' => 5,
    ]);
    $company = DeliveryCompany::factory()->create();
    $driver = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
    Sanctum::actingAs($driver->user);
    $point = ['latitude' => 33.5140, 'longitude' => 36.2767, 'accuracy' => 5];

    $this->postJson('/api/v1/delivery/driver/location', $point)->assertCreated();
    $this->travel(4)->minutes();
    $this->postJson('/api/v1/delivery/driver/location', $point)->assertCreated();

    $this->travel(2)->minutes();
    $this->artisan('delivery:mark-stale-drivers-offline')->assertSuccessful();
    expect(DeliveryDriverLocation::query()->where('driver_id', $driver->id)->count())->toBe(2)
        ->and($driver->fresh()->availability_status)->toBe('available');

    $source = \Modules\Resturants\Models\Order::factory()->create([
        'order_type' => 'delivery',
        'status' => 'ready_for_pickup',
    ]);
    $order = app(DeliveryOrderService::class)->create($company, [
        'sourceType' => 'restaurant_order',
        'sourceId' => $source->id,
        'customerName' => 'QA stationary dispatch',
        'customerPhone' => '+963900000001',
        'pickupAddress' => 'QA pickup',
        'pickupLatitude' => 33.5138,
        'pickupLongitude' => 36.2765,
        'dropoffAddress' => 'QA dropoff',
        'dropoffLatitude' => 33.5200,
        'dropoffLongitude' => 36.2900,
    ], (int) $source->user_id);
    app(DriverDispatchService::class)->dispatchByOrderId($order->id);
    $order->refresh();
    expect($order->status)->toBe(DeliveryOrderStatus::Offered->value)
        ->and($order->dispatch_phase)->toBe('radius')
        ->and($order->assignmentAttempts->first()?->driver_id)->toBe($driver->id);
});
