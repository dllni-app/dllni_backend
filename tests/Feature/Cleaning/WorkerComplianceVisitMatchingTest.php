<?php

declare(strict_types=1);

use App\Models\Worker;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Services\WorkerComplianceVisitMatcher;

beforeEach(function (): void {
    config()->set('cleaning.worker_compliance.enabled', true);
    config()->set('cleaning.worker_compliance.enabled_platforms', ['android']);
    config()->set('cleaning.worker_compliance.privacy_policy_url', 'https://example.test/worker-location-privacy');
    config()->set('cleaning.worker_compliance.maximum_accuracy_m', 50);
    config()->set('cleaning.worker_compliance.proximity_radius_m', 100);
    config()->set('cleaning.worker_compliance.minimum_sample_count', 4);
    config()->set('cleaning.worker_compliance.minimum_dwell_seconds', 600);
    config()->set('cleaning.worker_compliance.maximum_sample_gap_seconds', 240);
    config()->set('cleaning.worker_compliance.maximum_dwell_path_m', 300);
    config()->set('cleaning.worker_compliance.review_cooldown_hours', 24);
});

function createComplianceEligibleSite(Worker $worker, CleaningBooking $booking, string $siteKey = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): void
{
    DB::table('worker_compliance_site_eligibilities')->insert([
        'worker_id' => $worker->id,
        'cleaning_booking_id' => $booking->id,
        'source_type' => 'booking_assignment',
        'source_assignment_id' => random_int(1, 2_000_000_000),
        'site_key' => $siteKey,
        'latitude_encrypted' => Crypt::encryptString((string) $booking->address_latitude),
        'longitude_encrypted' => Crypt::encryptString((string) $booking->address_longitude),
        'site_verified_at' => now()->subDays(2),
        'served_at' => now()->subDays(1),
        'eligible_until' => now()->addDays(90),
        'created_at' => now()->subDay(),
        'updated_at' => now(),
    ]);
}

function createComplianceSampleBatch(
    Worker $worker,
    string $epoch,
    float $latitude,
    float $longitude,
    array $minuteOffsets = [15, 11, 7, 3],
): void
{
    foreach ($minuteOffsets as $offset) {
        DB::table('worker_compliance_samples')->insert([
            'worker_id' => $worker->id,
            'epoch' => $epoch,
            'client_id' => (string) Str::uuid(),
            'captured_at' => now()->subMinutes($offset),
            'received_at' => now(),
            'latitude_encrypted' => Crypt::encryptString((string) $latitude),
            'longitude_encrypted' => Crypt::encryptString((string) $longitude),
            'accuracy_m' => 10,
            'quality' => 'usable',
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

it('captures an encrypted site only for an accepted assignment and enables it only after verified service', function (): void {
    $worker = Worker::factory()->create();
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'number_of_workers' => 1,
    ]);
    $assignment = CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $booking->id,
        'worker_id' => $worker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value,
        'accepted_at' => now()->subHour(),
    ]);

    $snapshot = DB::table('worker_compliance_site_eligibilities')
        ->where('source_type', 'booking_assignment')
        ->where('source_assignment_id', $assignment->id)
        ->first();
    expect($snapshot)->not->toBeNull()
        ->and($snapshot->served_at)->toBeNull()
        ->and($snapshot->eligible_until)->not->toBeNull()
        ->and((float) Crypt::decryptString($snapshot->latitude_encrypted))->toBe(33.5138);

    $assignment->forceFill([
        'status' => CleaningBookingWorkerAssignmentStatus::Completed->value,
        'started_travel_at' => now()->subHour(),
        'arrived_at' => now()->subMinutes(50),
        'work_finished_at' => now()->subMinutes(10),
    ])->save();

    $eligible = DB::table('worker_compliance_site_eligibilities')->where('id', $snapshot->id)->first();
    expect($eligible->served_at)->not->toBeNull()
        ->and($eligible->eligible_until)->toBeGreaterThan(now()->toDateTimeString());
});

it('does not mark a multi-worker site eligible without verified attendance evidence', function (): void {
    $worker = Worker::factory()->create();
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'number_of_workers' => 2,
    ]);
    $assignment = CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $booking->id,
        'worker_id' => $worker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value,
        'accepted_at' => now()->subHour(),
    ]);

    $assignment->forceFill([
        'status' => CleaningBookingWorkerAssignmentStatus::Completed->value,
        'started_travel_at' => now()->subHour(),
        'arrived_at' => now()->subMinutes(50),
        'work_finished_at' => now()->subMinutes(10),
    ])->save();

    $snapshot = DB::table('worker_compliance_site_eligibilities')
        ->where('source_type', 'booking_assignment')
        ->where('source_assignment_id', $assignment->id)
        ->first();
    expect($snapshot->served_at)->toBeNull()
        ->and($snapshot->eligible_until)->not->toBeNull();
});

it('creates one review lead when verified prior service and a qualifying run exist', function (): void {
    $worker = Worker::factory()->create();
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'scheduled_date' => now()->subDays(2)->toDateString(),
        'scheduled_time' => '10:00:00',
    ]);
    $epoch = (string) Str::uuid();
    DB::table('worker_compliance_states')->insert([
        'worker_id' => $worker->id,
        'is_enrolled' => true,
        'platform' => 'android',
        'build' => '1',
        'epoch' => $epoch,
        'lease_expires_at' => now()->addHour(),
        'notice_version' => config('cleaning.worker_compliance.notice_version'),
        'last_reported_permission_state' => 'always',
        'last_reported_location_services_enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    createComplianceEligibleSite($worker, $booking);
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765);

    // Previously accepted samples must not be processed after permission or notice withdrawal.
    $matcher = app(WorkerComplianceVisitMatcher::class);
    DB::table('worker_compliance_states')->where('worker_id', $worker->id)->update([
        'last_reported_permission_state' => 'denied',
    ]);
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);
    DB::table('worker_compliance_states')->where('worker_id', $worker->id)->update([
        'last_reported_permission_state' => 'always',
    ]);
    $policyUrl = config('cleaning.worker_compliance.privacy_policy_url');
    config()->set('cleaning.worker_compliance.privacy_policy_url', '');
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);
    config()->set('cleaning.worker_compliance.privacy_policy_url', $policyUrl);
    config()->set('cleaning.worker_compliance.notice_version', 'new-notice');
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);
    config()->set('cleaning.worker_compliance.notice_version', DB::table('worker_compliance_states')->where('worker_id', $worker->id)->value('notice_version'));
    expect(DB::table('worker_compliance_review_cases')->count())->toBe(0);
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(1);

    $case = DB::table('worker_compliance_review_cases')->where('worker_id', $worker->id)->first();
    expect($case)->not->toBeNull()
        ->and($case->status)->toBe('new')
        ->and($case->reason_code)->toBe('potential_visit_needs_review')
        ->and($case->observation_started_at)->not->toBeNull()
        ->and($case->public_reference)->not->toBeNull()
        ->and($case->expires_at)->toBeNull();

    expect(DB::table('worker_compliance_review_events')->where('case_reference', $case->public_reference)->count())->toBe(1);
    expect(app(WorkerComplianceVisitMatcher::class)->evaluateWorker((int) $worker->id))->toBe(0)
        ->and(DB::table('worker_compliance_review_cases')->where('worker_id', $worker->id)->count())->toBe(1);

    // A later overlapping run extends the original observed visit.
    $originalStart = $case->observation_started_at;
    $this->travel(4)->minutes();
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765, [3]);
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);
    $extended = DB::table('worker_compliance_review_cases')->where('id', $case->id)->first();
    expect($extended->observation_started_at)->toBe($originalStart)
        ->and($extended->observation_ended_at)->not->toBe($case->observation_ended_at);

    // A new disconnected visit in the existing cooldown must not be
    // represented as a single continuous stay.
    $this->travel(35)->minutes();
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765);
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);
    $unchanged = DB::table('worker_compliance_review_cases')->where('id', $case->id)->first();
    expect($unchanged->observation_started_at)->toBe($extended->observation_started_at)
        ->and($unchanged->observation_ended_at)->toBe($extended->observation_ended_at);
});

it('only records proximity after this exact worker previously served the customer', function (): void {
    $worker = Worker::factory()->create();
    $otherWorker = Worker::factory()->create();
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'number_of_workers' => 1,
    ]);
    $epoch = (string) Str::uuid();
    DB::table('worker_compliance_states')->insert([
        'worker_id' => $worker->id,
        'is_enrolled' => true,
        'platform' => 'android',
        'build' => '1',
        'epoch' => $epoch,
        'lease_expires_at' => now()->addHour(),
        'notice_version' => config('cleaning.worker_compliance.notice_version'),
        'last_reported_permission_state' => 'always',
        'last_reported_location_services_enabled' => true,
    ]);
    $otherBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'customer_id' => $booking->customer_id,
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => $booking->address_latitude,
        'address_longitude' => $booking->address_longitude,
        'number_of_workers' => 1,
    ]);
    CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $otherBooking->id,
        'worker_id' => $otherWorker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::Completed->value,
        'accepted_at' => now()->subDays(2),
        'started_travel_at' => now()->subDay()->subHour(),
        'arrived_at' => now()->subDay()->subMinutes(45),
        'work_finished_at' => now()->subDay(),
    ]);
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765);
    $matcher = app(WorkerComplianceVisitMatcher::class);
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);

    $assignment = CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $booking->id,
        'worker_id' => $worker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value,
        'accepted_at' => now()->subDays(2),
    ]);
    expect($matcher->evaluateWorker((int) $worker->id))->toBe(0);
    expect(DB::table('worker_compliance_review_cases')->count())->toBe(0);

    $assignment->forceFill([
        'status' => CleaningBookingWorkerAssignmentStatus::Completed->value,
        'started_travel_at' => now()->subDay()->subHour(),
        'arrived_at' => now()->subDay()->subMinutes(45),
        'work_finished_at' => now()->subDay(),
    ])->save();

    expect($matcher->evaluateWorker((int) $worker->id))->toBe(1);
    $case = \Modules\Cleaning\Models\WorkerComplianceReviewCase::query()->sole();
    expect((int) $case->worker_id)->toBe((int) $worker->id)
        ->and((int) $case->cleaning_booking_id)->toBe((int) $booking->id)
        ->and((int) $case->booking->customer->id)->toBe((int) $booking->customer_id);
});

it('suppresses proximity when an official active same-site booking overlaps the observation', function (): void {
    $worker = Worker::factory()->create();
    $historicalBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'scheduled_date' => now()->subDays(2)->toDateString(),
        'scheduled_time' => '10:00:00',
    ]);
    $activeBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Cancelled->value,
        'number_of_workers' => 1,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'scheduled_date' => now()->toDateString(),
        'scheduled_time' => now()->subMinutes(20)->format('H:i:s'),
        'cancelled_at' => now()->subMinute(),
    ]);
    $epoch = (string) Str::uuid();
    DB::table('worker_compliance_states')->insert([
        'worker_id' => $worker->id,
        'is_enrolled' => true,
        'platform' => 'android',
        'build' => '1',
        'epoch' => $epoch,
        'lease_expires_at' => now()->addHour(),
        'notice_version' => config('cleaning.worker_compliance.notice_version'),
        'last_reported_permission_state' => 'always',
        'last_reported_location_services_enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    createComplianceEligibleSite($worker, $historicalBooking);
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765);
    CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $activeBooking->id,
        'worker_id' => $worker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::Cancelled->value,
        'accepted_at' => now()->subHour(),
        'started_travel_at' => now()->subMinutes(20),
        'arrived_at' => now()->subMinutes(15),
        'work_started_at' => now()->subMinutes(12),
    ]);

    expect(app(WorkerComplianceVisitMatcher::class)->evaluateWorker((int) $worker->id))->toBe(0)
        ->and(DB::table('worker_compliance_review_cases')->count())->toBe(0);
});

it('fails closed when an overlapping official assignment has no verifiable site coordinates', function (): void {
    $worker = Worker::factory()->create();
    $historicalBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'scheduled_date' => now()->subDays(2)->toDateString(),
        'scheduled_time' => '10:00:00',
    ]);
    $activeBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::InProgress->value,
        'number_of_workers' => 1,
        'address_latitude' => null,
        'address_longitude' => null,
        'scheduled_date' => now()->toDateString(),
        'scheduled_time' => now()->subMinutes(20)->format('H:i:s'),
    ]);
    $epoch = (string) Str::uuid();
    DB::table('worker_compliance_states')->insert([
        'worker_id' => $worker->id,
        'is_enrolled' => true,
        'platform' => 'android',
        'build' => '1',
        'epoch' => $epoch,
        'lease_expires_at' => now()->addHour(),
        'notice_version' => config('cleaning.worker_compliance.notice_version'),
        'last_reported_permission_state' => 'always',
        'last_reported_location_services_enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    createComplianceEligibleSite($worker, $historicalBooking);
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765);
    CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $activeBooking->id,
        'worker_id' => $worker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::InProgress->value,
        'accepted_at' => now()->subHour(),
        'started_travel_at' => now()->subMinutes(20),
        'arrived_at' => now()->subMinutes(15),
        'work_started_at' => now()->subMinutes(12),
    ]);

    expect(app(WorkerComplianceVisitMatcher::class)->evaluateWorker((int) $worker->id))->toBe(0)
        ->and(DB::table('worker_compliance_review_cases')->count())->toBe(0);
});

it('suppresses ambiguous proximity to two previously served customers', function (bool $sharedSite): void {
    $worker = Worker::factory()->create();
    $firstBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
        'scheduled_date' => now()->subDays(2)->toDateString(),
        'scheduled_time' => '10:00:00',
    ]);
    $secondBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'customer_id' => \App\Models\User::factory()->create()->id,
        'status' => CleaningBookingStatus::Completed->value,
        'address_latitude' => $sharedSite ? 33.5138 : 33.5139,
        'address_longitude' => 36.2765,
        'scheduled_date' => now()->subDays(3)->toDateString(),
        'scheduled_time' => '10:00:00',
    ]);
    $epoch = (string) Str::uuid();
    DB::table('worker_compliance_states')->insert([
        'worker_id' => $worker->id,
        'is_enrolled' => true,
        'platform' => 'android',
        'build' => '1',
        'epoch' => $epoch,
        'lease_expires_at' => now()->addHour(),
        'notice_version' => config('cleaning.worker_compliance.notice_version'),
        'last_reported_permission_state' => 'always',
        'last_reported_location_services_enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    createComplianceEligibleSite($worker, $firstBooking, str_repeat('a', 64));
    createComplianceEligibleSite($worker, $secondBooking, str_repeat($sharedSite ? 'a' : 'b', 64));
    createComplianceSampleBatch($worker, $epoch, 33.5138, 36.2765);

    expect(app(WorkerComplianceVisitMatcher::class)->evaluateWorker((int) $worker->id))->toBe(0)
        ->and(DB::table('worker_compliance_review_cases')->count())->toBe(0);
})->with([false, true]);
