<?php

declare(strict_types=1);

use App\Enums\WorkerCustomerRatingType;
use App\Models\User;
use App\Models\BookingReview;
use Modules\Cleaning\Services\CleaningBookingReviewService;
use App\Filament\Resources\Workers\Support\WorkerDashboardHistory;
use Spatie\Permission\Models\Role;
use App\Models\Worker;
use App\Models\WorkerCustomerRating;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\User\Services\EventAssistanceReviewService;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

it('rejects an event review before the whole parent event is completed', function (): void {
    [$booking, $workers] = makeReviewEvent(CleaningBookingStatus::InProgress->value, 1);

    expect(fn () => app(EventAssistanceReviewService::class)->submit($booking, [
        'reviews' => [[
            'workerId' => $workers[0]->id,
            'rating' => 5,
            'comment' => 'ممتاز',
        ]],
    ]))->toThrow(ValidationException::class);

    expect(WorkerCustomerRating::query()->where('booking_id', $booking->id)->count())->toBe(0);
});

it('stores one event review when the same worker participates in every session', function (): void {
    [$booking, $workers] = makeReviewEvent(CleaningBookingStatus::Completed->value, 1);

    $reviews = app(EventAssistanceReviewService::class)->submit($booking, [
        'reviews' => [[
            'workerId' => $workers[0]->id,
            'rating' => 5,
            'comment' => 'عامل ممتاز',
        ]],
    ]);

    expect($reviews)->toHaveCount(1)
        ->and(WorkerCustomerRating::query()
            ->where('booking_id', $booking->id)
            ->where('worker_id', $workers[0]->id)
            ->where('rating', 5)
            ->where('comment', 'عامل ممتاز')
            ->count())->toBe(1);
});

it('stores one group review for a completed event and exposes it only in participating worker history', function (): void {
    [$booking, $workers] = makeReviewEvent(CleaningBookingStatus::Completed->value, 3, [[0, 1], [1, 2], [0, 2]]);
    $reviews = app(CleaningBookingReviewService::class);
    $before = collect($workers)->map(fn (Worker $worker) => $worker->average_rating)->all();
    $review = $reviews->submit($booking, (int) $booking->customer_id, ['rating' => 4, 'comment' => 'Group service']);
    expect($review)->toBeInstanceOf(BookingReview::class)
        ->and($booking->reviews()->count())->toBe(1)
        ->and($booking->ratings()->count())->toBe(0);
    foreach ($workers as $index => $worker) {
        expect($worker->fresh()->average_rating)->toBe($before[$index])
            ->and($reviews->workerReview($booking, $worker))->toBe(['scope' => 'booking', 'rating' => 4, 'comment' => 'Group service']);
    }
    expect($reviews->workerReview($booking, Worker::factory()->create()))->toBeNull();

    $first = $booking->sessions()->orderBy('sequence')->firstOrFail();
    expect($reviews->workerReview($booking, $workers[2], $first))->toBeNull();
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
    $history = collect(WorkerDashboardHistory::rows($workers[0]))->where('booking_id', $booking->id);
    expect($history)->toHaveCount(2);
    foreach ($history as $row) {
        expect($row['review_scope'])->toBe('booking')
            ->and($row['review_rating'])->toBe(4);
    }
});

it('rejects group review before completion or from the wrong customer', function (): void {
    [$booking] = makeReviewEvent(CleaningBookingStatus::InProgress->value, 2);
    Sanctum::actingAs(User::query()->findOrFail($booking->customer_id));
    postJson("/api/v1/user/cleaning/orders/{$booking->id}/review", ['rating' => 4])->assertUnprocessable();
    Sanctum::actingAs(User::factory()->create());
    postJson("/api/v1/user/cleaning/orders/{$booking->id}/review", ['rating' => 4])->assertNotFound();
    expect($booking->reviews()->count())->toBe(0);
});

it('rejects legacy per-worker payloads for a group event', function (): void {
    [$booking, $workers] = makeReviewEvent(CleaningBookingStatus::Completed->value, 2);
    $service = app(EventAssistanceReviewService::class);

    expect(fn () => $service->submit($booking, [
        'reviews' => [
            ['workerId' => $workers[0]->id, 'rating' => 5],
            ['workerId' => $workers[0]->id, 'rating' => 4],
        ],
    ]))->toThrow(ValidationException::class);

    expect(fn () => $service->submit($booking->fresh(), [
        'reviews' => [
            ['workerId' => $workers[0]->id, 'rating' => 5],
        ],
    ]))->toThrow(ValidationException::class);

    expect(WorkerCustomerRating::query()->where('booking_id', $booking->id)->count())->toBe(0);
});

it('keeps a single immutable group review on retries', function (): void {
    [$booking] = makeReviewEvent(CleaningBookingStatus::Completed->value, 2);
    $service = app(CleaningBookingReviewService::class);
    $first = $service->submit($booking, (int) $booking->customer_id, ['rating' => 5]);
    $second = $service->submit($booking, (int) $booking->customer_id, ['rating' => 2]);
    expect($second->id)->toBe($first->id)
        ->and((int) $second->rating)->toBe(5)
        ->and($booking->reviews()->count())->toBe(1)
        ->and($booking->ratings()->count())->toBe(0);
});

it('keeps workerId required for ordinary cleaning reviews', function (): void {
    $customer = User::factory()->create();
    Sanctum::actingAs($customer);

    $booking = CleaningBooking::factory()->create([
        'customer_id' => $customer->id,
        'property_type' => 'apartment',
        'status' => CleaningBookingStatus::Completed->value,
    ]);

    postJson("/api/v1/user/cleaning/orders/{$booking->id}/review", [
        'rating' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors(['workerId']);
});

it('exposes group review capability and disables individual session reviews', function (): void {
    [$booking, $workers] = makeReviewEvent(CleaningBookingStatus::Completed->value, 2);
    $customer = User::query()->findOrFail($booking->customer_id);
    Sanctum::actingAs($customer);
    $url = "/api/v1/cleaning-bookings/{$booking->id}/schedule";
    getJson($url)->assertOk()->assertJsonPath('data.reviewScope', 'booking')
        ->assertJsonPath('data.canReview', true)->assertJsonPath('data.hasReview', false)
        ->assertJsonPath('data.schedule.sessions.0.canReview', false);
    $reviewUrl = "/api/v1/user/cleaning/orders/{$booking->id}/review";
    postJson($reviewUrl, ['workerId' => $workers[0]->id, 'rating' => 5])->assertUnprocessable();
    $session = $booking->sessions()->firstOrFail();
    postJson("/api/v1/cleaning-bookings/{$booking->id}/sessions/{$session->id}/review", [
        'workerId' => $workers[0]->id, 'rating' => 5,
    ])->assertUnprocessable();
    postJson($reviewUrl, ['rating' => 4, 'comment' => 'Group review'])->assertOk();
    getJson($url)->assertOk()->assertJsonPath('data.canReview', false)->assertJsonPath('data.hasReview', true)
        ->assertJsonPath('data.bookingReview.rating', 4);
    expect($booking->ratings()->count())->toBe(0);
    Sanctum::actingAs($workers[0]->user);
    getJson($url)->assertOk()->assertJsonPath('data.bookingReview.scope', 'booking')
        ->assertJsonPath('data.bookingReview.rating', 4);
    Sanctum::actingAs(Worker::factory()->create()->user);
    getJson($url)->assertForbidden();
});

it('stores independent V3 daily booking reviews with no sibling or superseded execution leakage', function (): void {
    [$first, $workers] = makeReviewEvent(CleaningBookingStatus::Completed->value, 2, [[0, 1]]);
    $first->forceFill(['contract_version' => 'v3', 'property_type' => 'apartment', 'booking_kind' => 'supervised_team'])->saveQuietly();
    [$second] = makeReviewEvent(CleaningBookingStatus::Completed->value, 2, [[0, 1]]);
    $second->forceFill(['contract_version' => 'v3', 'property_type' => 'apartment', 'booking_kind' => 'supervised_team', 'customer_id' => $first->customer_id])->saveQuietly();
    $retiredWorker = Worker::factory()->create();
    $retired = $first->sessions()->create([
        'sequence' => 2, 'session_type' => 'event_day', 'calculation_mode' => 'hours',
        'scheduled_date' => now()->subDays(2)->toDateString(), 'scheduled_time' => '10:00',
        'duration_hours' => 2, 'required_workers' => 2, 'status' => 'superseded',
    ]);
    $retired->workerAssignments()->create([
        'worker_id' => $retiredWorker->id, 'status' => 'completed', 'accepted_at' => now()->subDay(),
        'work_started_at' => now()->subHours(3), 'work_finished_at' => now()->subHour(),
    ]);
    $reviewer = app(CleaningBookingReviewService::class);
    $reviewer->submit($first, (int) $first->customer_id, ['rating' => 3]);
    expect($reviewer->bookingReview($second))->toBeNull();
    $reviewer->submit($second, (int) $second->customer_id, ['rating' => 5]);
    expect($reviewer->bookingReview($first)['rating'])->toBe(3)
        ->and($reviewer->bookingReview($second)['rating'])->toBe(5)
        ->and($reviewer->workerReview($second, $workers[0]))->toBeNull()
        ->and($reviewer->workerReview($first, $retiredWorker))->toBeNull();
});

it('shows one completed group review through the assigned supervisor and worker endpoints', function (): void {
    $booking = CleaningBooking::factory()->create([
        'booking_kind' => 'supervised_team', 'number_of_workers' => 2, 'property_type' => 'apartment',
        'status' => CleaningBookingStatus::Completed, 'supervised_state' => 'completed',
    ]);
    $member = Worker::factory()->create();
    $booking->workerAssignments()->create([
        'worker_id' => $member->id, 'status' => 'completed', 'accepted_at' => now()->subDay(),
        'work_started_at' => now()->subHours(3), 'work_finished_at' => now()->subHour(),
    ]);
    $supervisor = User::factory()->create(['is_active' => true]);
    $supervisor->assignRole(Role::findOrCreate('Cleaning Supervisor', 'web'));
    $outsider = User::factory()->create(['is_active' => true]);
    $outsider->assignRole('Cleaning Supervisor');
    \Illuminate\Support\Facades\DB::table('cleaning_supervisor_assignments')->insert([
        'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $supervisor->id,
        'active_slot' => 1, 'assigned_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    Sanctum::actingAs(User::query()->findOrFail($booking->customer_id));
    postJson("/api/v1/user/cleaning/orders/{$booking->id}/review", ['rating' => 5, 'comment' => 'Verified service'])->assertOk();
    getJson("/api/v1/supervised-team/customer/bookings/{$booking->id}")
        ->assertOk()->assertJsonPath('data.booking.bookingReview.rating', 5)
        ->assertJsonPath('data.booking.canReview', false);
    Sanctum::actingAs($supervisor);
    getJson("/api/v1/supervisor/bookings/{$booking->id}")
        ->assertOk()->assertJsonPath('data.bookingReview.rating', 5)
        ->assertJsonPath('data.bookingReview.comment', 'Verified service');
    Sanctum::actingAs($outsider);
    getJson("/api/v1/supervisor/bookings/{$booking->id}")->assertNotFound();
    Sanctum::actingAs($member->user);
    getJson("/api/v1/cleaning/supervised-worker/bookings/{$booking->id}")
        ->assertOk()->assertJsonPath('data.bookingReview.scope', 'booking')
        ->assertJsonPath('data.bookingReview.rating', 5);
});

/**
 * @param  array<int,array<int,int>>|null  $sessionWorkerIndexes
 * @return array{0:CleaningBooking,1:array<int,Worker>}
 */
function makeReviewEvent(string $status, int $workerCount, ?array $sessionWorkerIndexes = null): array
{
    $customer = User::factory()->create();
    $booking = CleaningBooking::factory()->create([
        'customer_id' => $customer->id,
        'property_type' => 'event_assistance',
        'status' => $status,
        'number_of_workers' => $workerCount,
        'scheduled_date' => now()->subDays(2)->toDateString(),
        'scheduled_time' => '10:00',
    ]);

    $workers = [];
    for ($index = 0; $index < $workerCount; $index++) {
        $workerUser = User::factory()->create();
        $workers[] = Worker::factory()->create([
            'user_id' => $workerUser->id,
            'is_active' => true,
        ]);
    }

    $sessionWorkerIndexes ??= [
        range(0, $workerCount - 1),
        range(0, $workerCount - 1),
    ];

    foreach ($sessionWorkerIndexes as $sessionIndex => $workerIndexes) {
        $sequence = $sessionIndex + 1;
        $session = CleaningBookingSession::query()->create([
            'cleaning_booking_id' => $booking->id,
            'sequence' => $sequence,
            'session_type' => 'event_day',
            'calculation_mode' => 'hours',
            'scheduled_date' => now()->subDays(count($sessionWorkerIndexes) - $sessionIndex)->toDateString(),
            'scheduled_time' => '10:00',
            'duration_hours' => 2,
            'required_workers' => count($workerIndexes),
            'coverage_status' => 'fully_covered',
            'status' => $status === CleaningBookingStatus::Completed->value ? 'completed' : 'in_progress',
            'base_price' => 1000,
            'total_price' => 1000,
            'is_pricing_final' => true,
            'work_started_at' => now()->subDay(),
            'work_finished_at' => $status === CleaningBookingStatus::Completed->value ? now()->subHours(2) : null,
            'customer_completed_at' => $status === CleaningBookingStatus::Completed->value ? now()->subHours(2) : null,
        ]);

        foreach ($workerIndexes as $workerIndex) {
            $worker = $workers[$workerIndex];
            CleaningBookingSessionWorkerAssignment::query()->create([
                'cleaning_booking_session_id' => $session->id,
                'worker_id' => $worker->id,
                'status' => $status === CleaningBookingStatus::Completed->value ? 'completed' : 'in_progress',
                'accepted_at' => now()->subDays(4),
                'work_started_at' => now()->subDay(),
                'work_finished_at' => $status === CleaningBookingStatus::Completed->value ? now()->subHours(2) : null,
                'service_share_amount' => 500,
                'travel_fee' => 0,
                'admin_margin_amount' => 50,
                'worker_amount' => 450,
                'currency' => 'SYP',
            ]);
        }
    }

    return [$booking->fresh(), $workers];
}
