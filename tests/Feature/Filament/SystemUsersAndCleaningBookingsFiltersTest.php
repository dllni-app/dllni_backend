<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Filament\Resources\CleaningBookings\Pages\ListCleaningBookings;
use App\Filament\Resources\SystemUsers\Pages\ListSystemUsers;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $guardName = (string) config('auth.defaults.guard', 'web');
    Role::findOrCreate('admin', $guardName);

    $adminUser = User::factory()->create([
        'email' => 'dashboard-user-filters-admin@example.com',
    ]);
    $adminUser->assignRole('admin');

    $this->actingAs($adminUser);
});

it('filters system users by customer account type', function (): void {
    $customer = User::factory()->create([
        'module_type' => null,
    ]);
    $cleaningWorker = User::factory()->create([
        'module_type' => UserModuleType::CleaningWorker->value,
    ]);

    Livewire::test(ListSystemUsers::class)
        ->filterTable('module_type', 'customer')
        ->assertCanSeeTableRecords([$customer])
        ->assertCanNotSeeTableRecords([$cleaningWorker]);
});

it('filters cleaning bookings by the selected customer', function (): void {
    $selectedCustomer = User::factory()->create();
    $otherCustomer = User::factory()->create();

    $selectedCustomerBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'customer_id' => $selectedCustomer->id,
    ]);
    $otherCustomerBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'customer_id' => $otherCustomer->id,
    ]);

    Livewire::test(ListCleaningBookings::class)
        ->filterTable('customer', $selectedCustomer->id)
        ->assertCanSeeTableRecords([$selectedCustomerBooking])
        ->assertCanNotSeeTableRecords([$otherCustomerBooking]);
});

it('filters exact scheduled execution dates without using another booking day', function (): void {
    $selected = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'scheduled_date' => now()->addDays(8)->toDateString(),
    ]);
    $other = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'scheduled_date' => now()->addDays(9)->toDateString(),
    ]);
    $selected->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->addDays(2)->toDateString(),
        'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 1, 'status' => 'scheduled',
    ]);
    $other->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->addDays(3)->toDateString(),
        'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 1, 'status' => 'scheduled',
    ]);

    Livewire::test(ListCleaningBookings::class)
        ->filterTable('scheduled_range', [
            'from' => now()->addDays(2)->toDateString(),
            'until' => now()->addDays(2)->toDateString(),
        ])
        ->assertCanSeeTableRecords([$selected])
        ->assertCanNotSeeTableRecords([$other]);
});

it('distinguishes persisted operational holds from cancelled and legacy records', function (): void {
    $held = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'pending']);
    $held->forceFill(['contract_version' => 'v3', 'property_details' => ['v3_admission_hold' => true]])->saveQuietly();
    $cancelled = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'cancelled']);
    $cancelled->forceFill(['contract_version' => 'v3', 'property_details' => ['v3_admission_hold' => true]])->saveQuietly();
    $legacy = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'pending']);

    Livewire::test(ListCleaningBookings::class)
        ->filterTable('operational_hold')
        ->assertCanSeeTableRecords([$held])
        ->assertCanNotSeeTableRecords([$cancelled, $legacy]);
    Livewire::test(ListCleaningBookings::class)
        ->set('activeTab', 'attention')
        ->assertCanSeeTableRecords([$held])
        ->assertCanNotSeeTableRecords([$cancelled, $legacy]);
});

it('matches workers on exact booking executions and current supervisors without matching released assignments', function (): void {
    $worker = Worker::factory()->create();
    $supervisor = User::factory()->create();
    $selected = \Tests\Support\HistoricalCleaningBookingFixture::create(['number_of_workers' => 2]);
    $other = \Tests\Support\HistoricalCleaningBookingFixture::create(['number_of_workers' => 2]);
    foreach ([$selected, $other] as $index => $booking) {
        $session = $booking->sessions()->create([
            'sequence' => 1, 'scheduled_date' => now()->addDays($index + 1)->toDateString(),
            'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 2, 'status' => 'scheduled',
        ]);
        $session->workerAssignments()->create([
            'worker_id' => $worker->id, 'status' => 'accepted',
            'released_at' => $index === 0 ? null : now(),
        ]);
        DB::table('cleaning_supervisor_assignments')->insert([
            'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $supervisor->id,
            'assigned_by_user_id' => auth()->id(), 'assigned_at' => now(),
            'released_at' => $index === 0 ? null : now(), 'active_slot' => $index === 0 ? 1 : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    Livewire::test(ListCleaningBookings::class)
        ->filterTable('worker', ['id' => $worker->id])
        ->assertCanSeeTableRecords([$selected])
        ->assertCanNotSeeTableRecords([$other]);
    Livewire::test(ListCleaningBookings::class)
        ->filterTable('supervisor', ['id' => $supervisor->id])
        ->assertCanSeeTableRecords([$selected])
        ->assertCanNotSeeTableRecords([$other]);
});

it('uses exact V3 execution rosters instead of parent statuses for team filters', function (): void {
    $bookings = collect([0, 1, 2])->map(function (int $count): CleaningBooking {
        $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
            'status' => 'pending', 'property_type' => 'apartment', 'number_of_workers' => 2,
        ]);
        $booking->forceFill(['contract_version' => 'v3', 'property_details' => ['v3_admission_hold' => true]])->saveQuietly();
        $session = $booking->sessions()->create([
            'sequence' => 1, 'scheduled_date' => now()->addDay()->toDateString(),
            'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 2, 'status' => 'scheduled',
        ]);
        for ($i = 0; $i < $count; $i++) {
            $session->workerAssignments()->create([
                'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted',
            ]);
        }
        $loaded = $booking->fresh(['sessions.workerAssignments']);
        $presentation = app(\Modules\Cleaning\Services\CleaningBookingTeamPresentation::class);
        expect($presentation->counts($loaded, preferLoaded: true))->toBe($presentation->counts($booking));
        return $booking;
    });
    Livewire::test(ListCleaningBookings::class)
        ->filterTable('partial_team')
        ->assertCanSeeTableRecords([$bookings[1]])
        ->assertCanNotSeeTableRecords([$bookings[0], $bookings[2]]);
    Livewire::test(ListCleaningBookings::class)
        ->filterTable('fulfilled_team')
        ->assertCanSeeTableRecords([$bookings[2]])
        ->assertCanNotSeeTableRecords([$bookings[0], $bookings[1]]);
});

it('retains supervisor review without a legacy financial review queue', function (): void {
    $supervised = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'booking_kind' => 'standard', 'status' => 'worker_assigned', 'number_of_workers' => 2,
        'scheduled_date' => now()->addDays(5)->toDateString(), 'scheduled_time' => '10:00', 'estimated_hours' => 2,
    ]);
    $single = \Tests\Support\HistoricalCleaningBookingFixture::create(['booking_kind' => 'standard', 'status' => 'worker_assigned', 'number_of_workers' => 1]);
    $assigned = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'booking_kind' => 'standard', 'status' => 'worker_assigned', 'number_of_workers' => 2,
        'scheduled_date' => now()->addDays(5)->toDateString(), 'scheduled_time' => '12:00', 'estimated_hours' => 2,
    ]);
    DB::table('cleaning_supervisor_assignments')->insert([
        'cleaning_booking_id' => $assigned->id, 'supervisor_user_id' => User::factory()->create()->id,
        'assigned_by_user_id' => auth()->id(), 'assigned_at' => now(), 'active_slot' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Livewire::test(ListCleaningBookings::class)->set('activeTab', 'supervisor_review')
        ->assertCanSeeTableRecords([$supervised])
        ->assertCanNotSeeTableRecords([$single, $assigned]);
});

it('does not classify completed visits as needing operational review solely because settlement is pending', function (): void {
    config(['shamcash.cleaning_required' => true]);

    $unsettled = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'completed', 'number_of_workers' => 1]);
    $unsettled->forceFill(['contract_version' => 'v3'])->saveQuietly();
    $unsettled->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->toDateString(), 'scheduled_time' => '09:00',
        'duration_hours' => 2, 'required_workers' => 1, 'status' => 'completed', 'payment_status' => 'pending',
    ]);
    $page = Livewire::test(ListCleaningBookings::class);
    expect($page->instance()->getTabs())->not->toHaveKey('financial_review')
        ->and($page->instance()->getTable()->getFilter('review_condition')->getOptions())->not->toHaveKey('financial_review');

    $page->set('activeTab', 'completed')->assertCanSeeTableRecords([$unsettled]);
    $page->set('activeTab', 'attention')->assertCanNotSeeTableRecords([$unsettled]);

    $summary = \App\Filament\Support\CleaningDashboardSummary::bookings();
    expect($summary['attentionCount'])->toBe(0)
        ->and($unsettled->sessions()->first()->payment_status)->toBe('pending');
});

it('filters related review records in one booking table and presents the source records in booking details', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'in_progress']);
    $other = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'in_progress']);
    $worker = Worker::factory()->create();
    $booking->scheduleChangeRequests()->create([
        'customer_id' => $booking->customer_id, 'change_type' => 'schedule', 'status' => 'pending',
        'revision_token' => str_repeat('a', 64), 'affected_session_ids' => [], 'before_snapshot' => [], 'proposed_snapshot' => [],
    ]);
    \Modules\Cleaning\Models\CleaningBookingPriceAdjustmentRequest::query()->create([
        'cleaning_booking_id' => $booking->id, 'worker_id' => $worker->id,
        'old_total_price' => 100, 'proposed_total_price' => 150, 'status' => 'pending',
        'reason' => 'QA PRICE REVIEW RECORD',
    ]);
    \Modules\Cleaning\Models\CleaningCustomerIncident::query()->create([
        'booking_id' => $booking->id, 'visit_key' => 0, 'customer_id' => $booking->customer_id,
        'reporter_user_id' => $worker->user_id, 'reporter_role' => 'worker',
        'categories' => ['payment_problem'], 'description' => 'QA INCIDENT RECORD',
    ]);
    \Modules\Cleaning\Models\CleaningTimeWarning::withoutEvents(fn () => \Modules\Cleaning\Models\CleaningTimeWarning::query()->create([
        'booking_id' => $booking->id, 'booking_type' => $booking->getMorphClass(), 'sent_at' => now(),
        'customer_response' => 'extend_time', 'customer_responded_at' => now(),
    ]));
    foreach (['pending_schedule_change', 'pending_price_change', 'customer_incident', 'pending_extension'] as $condition) {
        Livewire::test(ListCleaningBookings::class)
            ->filterTable('review_condition', $condition)
            ->assertCanSeeTableRecords([$booking])
            ->assertCanNotSeeTableRecords([$other]);
    }
    $this->get(\App\Filament\Resources\CleaningBookings\CleaningBookingResource::getUrl('view', ['record' => $booking], isAbsolute: false))
        ->assertOk()->assertSee('QA PRICE REVIEW RECORD')->assertSee('QA INCIDENT RECORD');
});
