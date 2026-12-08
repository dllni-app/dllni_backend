<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningAttendanceIncidents\CleaningAttendanceIncidentResource;
use App\Filament\Resources\CleaningAttendanceIncidents\Pages\ListCleaningAttendanceIncidents;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningCustomerIncidents\CleaningCustomerIncidentResource;
use App\Filament\Resources\CleaningCustomerIncidents\Pages\ListCleaningCustomerIncidents;
use App\Filament\Resources\CleaningScheduleChangeRequests\Pages\ListCleaningScheduleChangeRequests;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningCustomerIncident;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    app()->setLocale('en');
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
});

it('shows customer reports by booking and person rather than raw record IDs', function (): void {
    $customer = User::factory()->create(['name' => 'Demo Customer']);
    $worker = User::factory()->create(['name' => 'Demo Reporter']);
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create(['customer_id' => $customer->id]);
    $report = CleaningCustomerIncident::query()->create([
        'booking_id' => $booking->id, 'visit_key' => 0, 'customer_id' => $customer->id,
        'reporter_user_id' => $worker->id, 'reporter_role' => 'worker',
        'categories' => ['payment_problem', 'mistreatment'], 'description' => 'The customer reported a payment issue.',
    ]);
    $other = CleaningCustomerIncident::query()->create([
        'booking_id' => \Tests\Support\HistoricalCleaningBookingFixture::create(['customer_id' => $customer->id])->id,
        'visit_key' => 0, 'customer_id' => $customer->id,
        'reporter_user_id' => $worker->id, 'reporter_role' => 'supervisor',
        'categories' => ['scope_violation'], 'description' => 'Different report.',
    ]);
    Livewire::test(ListCleaningCustomerIncidents::class)
        ->assertCanSeeTableRecords([$report, $other])
        ->assertSee('Demo Customer')->assertSee('Demo Reporter')
        ->assertSee('Payment problem')->assertSee('Mistreatment')
        ->assertSee(CleaningBooking::displayNumber($booking->booking_number))
        ->assertSee(CleaningBookingResource::getUrl('view', ['record' => $booking]))
        ->filterTable('category', 'payment_problem')->assertCanSeeTableRecords([$report])->assertCanNotSeeTableRecords([$other]);
    $this->actingAs(User::factory()->create(['is_active' => true]));
    expect(CleaningCustomerIncidentResource::canViewAny())->toBeFalse();
});

it('shows persisted attendance reports regardless of execution type and excludes unreported assignments', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    $worker = Worker::factory()->create();
    $session = $booking->sessions()->create([
        'sequence' => 1, 'session_type' => 'standard', 'scheduled_date' => now()->toDateString(),
        'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 2, 'status' => 'worker_assigned',
    ]);
    $report = $session->workerAssignments()->create([
        'worker_id' => $worker->id, 'status' => 'accepted', 'late_reported_at' => now(),
    ]);
    $unreported = $session->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted',
    ]);
    Livewire::test(ListCleaningAttendanceIncidents::class)->resetTableFilters()
        ->assertCanSeeTableRecords([$report])->assertCanNotSeeTableRecords([$unreported])
        ->assertSee(CleaningBooking::displayNumber($booking->booking_number))
        ->searchTable(CleaningBooking::displayNumber($booking->booking_number))
        ->assertCanSeeTableRecords([$report]);
    $this->get(CleaningAttendanceIncidentResource::getUrl('view', ['record' => $report], isAbsolute: false))
        ->assertSuccessful()->assertSee(CleaningBooking::displayNumber($booking->booking_number));
});

it('shows proposed and original dates and actual worker responses on the existing schedule change list', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    $change = $booking->scheduleChangeRequests()->create([
        'customer_id' => $booking->customer_id, 'change_type' => 'schedule', 'status' => 'pending',
        'revision_token' => (string) Str::uuid(), 'affected_session_ids' => [],
        'before_snapshot' => ['sessions' => [['date' => '2026-12-01', 'time' => '09:00']]],
        'proposed_snapshot' => ['sessions' => [['date' => '2026-12-02', 'time' => '11:00']]],
    ]);
    foreach (['accepted', 'pending', 'rejected'] as $decision) {
        $change->decisions()->create(['worker_id' => Worker::factory()->create()->id, 'decision' => $decision]);
    }
    Livewire::test(ListCleaningScheduleChangeRequests::class)
        ->assertCanSeeTableRecords([$change])->assertSee('2026-12-02 11:00')
        ->assertSee('2026-12-01 09:00')
        ->assertSee('1 accepted · 1 pending · 1 rejected')
        ->assertSee(CleaningBookingResource::getUrl('view', ['record' => $booking]))
        ->filterTable('status', 'applied')->assertCanNotSeeTableRecords([$change]);
});
