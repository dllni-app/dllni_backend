<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Modules\Delivery\Jobs\MarkStaleDriversOfflineJob;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;

it('updates stale driver availability in the scheduled command without a queue worker', function (): void {
    Queue::fake();
    config(['delivery.dispatch.stale_location_minutes' => 5]);
    $company = DeliveryCompany::factory()->create();
    $stale = DeliveryDriver::factory()->available()->create([
        'company_id' => $company->id,
        'last_seen_at' => now()->subMinutes(6),
    ]);
    $fresh = DeliveryDriver::factory()->available()->create([
        'company_id' => $company->id,
        'last_seen_at' => now(),
    ]);
    $busy = DeliveryDriver::factory()->create([
        'company_id' => $company->id,
        'availability_status' => 'busy',
        'last_seen_at' => now()->subMinutes(10),
    ]);

    $this->artisan('delivery:mark-stale-drivers-offline')->assertSuccessful();

    expect($stale->fresh()->availability_status)->toBe('offline')
        ->and($fresh->fresh()->availability_status)->toBe('available')
        ->and($busy->fresh()->availability_status)->toBe('busy');
    Queue::assertNotPushed(MarkStaleDriversOfflineJob::class);
});
