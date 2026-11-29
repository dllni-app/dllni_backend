<?php

declare(strict_types=1);

use App\Jobs\NotifyEligibleWorkersNewOrderJob;
use App\Models\User;
use App\Models\Worker;
use App\Notifications\Cleaning\NewOrderRequestNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningNeighborhood;
use Modules\Cleaning\Services\CleaningGeographicDispatchService;

function createGeographicWorker(CleaningNeighborhood $neighborhood, array $attributes = []): array
{
    $user = User::factory()->create();
    $worker = Worker::factory()->financiallyEligible()->create(array_merge([
        'user_id' => $user->id,
        'gender' => 'male',
        'is_active' => true,
        'is_suspended' => false,
        'trust_score' => 80,
        'home_address' => 'Worker Home',
        'home_latitude' => 36.20,
        'home_longitude' => 37.15,
    ], $attributes));
    DB::table('worker_latest_locations')->insert([
        'worker_id' => $worker->id,
        'latitude' => $attributes['home_latitude'] ?? 36.20,
        'longitude' => $attributes['home_longitude'] ?? 37.15,
        'recorded_at' => now(),
        'updated_at' => now(),
    ]);

    return [$user, $worker];
}

it('dispatches by live GPS without configured worker areas', function (): void {
    Notification::fake();

    $neighborhoodA = CleaningNeighborhood::factory()->create(['name_ar' => 'Aziziyah']);
    $neighborhoodB = CleaningNeighborhood::factory()->create(['name_ar' => 'Jamiliyah']);
    [$userA] = createGeographicWorker($neighborhoodA);
    [$userB] = createGeographicWorker($neighborhoodB, ['home_latitude' => 36.50, 'home_longitude' => 37.50]);

    $booking = CleaningBooking::factory()->create([
        'status' => CleaningBookingStatus::Pending->value,
        'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => now()->addHour()->format('H:i'),
        'gender_preference' => 'any',
        'neighborhood_id' => $neighborhoodA->id,
        'neighborhood_name' => $neighborhoodA->name_ar,
        'address_latitude' => 36.20,
        'address_longitude' => 37.15,
    ]);

    (new NotifyEligibleWorkersNewOrderJob($booking->id))->handle();

    Notification::assertSentTo($userA, NewOrderRequestNotification::class);
    Notification::assertNotSentTo($userB, NewOrderRequestNotification::class);
});

it('keeps the geographic radius bypass for urgent same-day bookings', function (): void {
    $this->travelTo(\Carbon\Carbon::parse('2026-11-28 09:00:00', 'Asia/Damascus'));
    Notification::fake();

    $neighborhood = CleaningNeighborhood::factory()->create(['name_ar' => 'Urgent coverage']);
    [$user, $worker] = createGeographicWorker($neighborhood, [
        'home_latitude' => 36.50,
        'home_longitude' => 37.50,
    ]);

    $booking = CleaningBooking::factory()->create([
        'status' => CleaningBookingStatus::Pending->value,
        'worker_id' => null,
        'scheduled_date' => now('Asia/Damascus')->toDateString(),
        'scheduled_time' => now('Asia/Damascus')->addHour()->format('H:i'),
        'gender_preference' => 'any',
        'address_latitude' => 36.20,
        'address_longitude' => 37.15,
    ])->fresh();

    $dispatch = app(CleaningGeographicDispatchService::class);

    expect((bool) data_get($booking->property_details, 'is_hot_order'))->toBeTrue()
        ->and($dispatch->workerDistanceKm($worker, $booking))
        ->toBeGreaterThan($dispatch->radiusKm($booking))
        ->and($dispatch->isWithinRadius($worker, $booking))->toBeTrue();

    (new NotifyEligibleWorkersNewOrderJob($booking->id))->handle();

    Notification::assertSentTo($user, NewOrderRequestNotification::class);

    Sanctum::actingAs($user);
    $this->postJson("/api/v1/cleaning-bookings/{$booking->id}/accept")->assertOk();
});

it('shows only pending bookings within dispatch radius even without notifications', function (): void {
    $neighborhoodA = CleaningNeighborhood::factory()->create(['name_ar' => 'Aziziyah']);
    $neighborhoodB = CleaningNeighborhood::factory()->create(['name_ar' => 'Jamiliyah']);
    [$user] = createGeographicWorker($neighborhoodA);

    Sanctum::actingAs($user);

    $insideAreaBooking = CleaningBooking::factory()->create([
        'status' => CleaningBookingStatus::Pending->value,
        'worker_id' => null,
        'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => now()->addHour()->format('H:i'),
        'gender_preference' => 'any',
        'neighborhood_id' => $neighborhoodA->id,
        'neighborhood_name' => $neighborhoodA->name_ar,
        'address_latitude' => 36.20,
        'address_longitude' => 37.15,
    ]);
    $outsideAreaBooking = CleaningBooking::factory()->create([
        'status' => CleaningBookingStatus::Pending->value,
        'worker_id' => null,
        'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => now()->addHour()->format('H:i'),
        'gender_preference' => 'any',
        'neighborhood_id' => $neighborhoodB->id,
        'neighborhood_name' => $neighborhoodB->name_ar,
        'address_latitude' => 36.50,
        'address_longitude' => 37.50,
    ]);

    $response = $this->getJson('/api/v1/cleaning-bookings?filter[forCurrentWorker]=1&filter[status]=pending');

    $response->assertOk()
        ->assertJsonCount(1, 'data');

    $bookingIds = collect($response->json('data'))
        ->pluck('id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->all();

    expect($bookingIds)->toContain($insideAreaBooking->id);
    expect($bookingIds)->not->toContain($outsideAreaBooking->id);
});

it('blocks accepting bookings outside the geographic dispatch radius', function (): void {
    $neighborhoodA = CleaningNeighborhood::factory()->create(['name_ar' => 'Aziziyah']);
    $neighborhoodB = CleaningNeighborhood::factory()->create(['name_ar' => 'Jamiliyah']);
    [$user] = createGeographicWorker($neighborhoodA);

    Sanctum::actingAs($user);

    $booking = CleaningBooking::factory()->create([
        'status' => CleaningBookingStatus::Pending->value,
        'worker_id' => null,
        'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => now()->addHour()->format('H:i'),
        'gender_preference' => 'any',
        'address_latitude' => 36.50,
        'address_longitude' => 37.50,
        'neighborhood_id' => $neighborhoodB->id,
        'neighborhood_name' => $neighborhoodB->name_ar,
    ]);

    $this->postJson("/api/v1/cleaning-bookings/{$booking->id}/accept")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['worker']);
});
