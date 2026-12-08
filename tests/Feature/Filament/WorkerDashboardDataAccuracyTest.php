<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Enums\WorkerCustomerRatingType;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\Workers\Pages\ListWorkers;
use App\Filament\Resources\Workers\Pages\ViewWorker;
use App\Filament\Resources\Workers\Support\WorkerDashboardData as Data;
use App\Filament\Resources\Workers\Support\WorkerDashboardHistory as History;
use App\Models\CleaningWorkerDeposit;
use App\Models\Dispute;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerCustomerRating;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningV3CashSettlementService;
use Modules\Cleaning\Services\WorkerOrderSolvencyService;
use Modules\Cleaning\Services\CleaningBookingSessionSolvencyService;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
});

function dashboardWorker(array $attributes = [], array $userAttributes = []): Worker
{
    return Worker::factory()->create([
        'user_id' => User::factory()->create([
            'is_active' => true, 'module_type' => UserModuleType::CleaningWorker->value, ...$userAttributes,
        ])->id,
        'is_active' => true, 'is_suspended' => false, ...$attributes,
    ]);
}

it('keeps administrative status, work preferences and phone search consistent with the worker records', function (): void {
    $active = dashboardWorker(['preferred_work_types' => ['hourly']], ['phone' => '+963900123456']);
    $default = dashboardWorker(['preferred_work_types' => null]);
    $suspended = dashboardWorker(['is_suspended' => true]);
    $disabled = dashboardWorker([], ['is_active' => false]);
    expect(Data::accountStatus($active))->toBe('active')
        ->and(Data::accountStatus($suspended))->toBe('suspended')
        ->and(Data::accountStatus($disabled))->toBe('inactive')
        ->and(Data::dispatchReason($disabled))->toBe('worker_inactive')
        ->and($default->preferredWorkTypes())->toBe(['cleaning', 'events', 'hourly']);
    Livewire::test(ListWorkers::class)->resetTableFilters()->set('activeTab', 'active')
        ->assertCanSeeTableRecords([$active, $default])->assertCanNotSeeTableRecords([$suspended, $disabled]);
    Livewire::test(ListWorkers::class)->resetTableFilters()->set('activeTab', 'inactive')
        ->assertCanSeeTableRecords([$disabled])->assertCanNotSeeTableRecords([$active, $suspended]);
    Livewire::test(ListWorkers::class)->resetTableFilters()->filterTable('preferred_work_types', 'cleaning')
        ->assertCanSeeTableRecords([$default])->assertCanNotSeeTableRecords([$active]);
    Livewire::test(ListWorkers::class)->resetTableFilters()->searchTable('900123456')
        ->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$default]);
});

it('distinguishes direct customer ratings from historical counters and opposite-direction ratings', function (): void {
    $worker = dashboardWorker(['average_rating' => 4.9]);
    expect(Data::rating($worker))->toBeNull()->and(Data::ratingCount($worker))->toBe(0);
    $customer = User::factory()->create();
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    foreach ([[WorkerCustomerRatingType::CustomerToWorker, 4], [WorkerCustomerRatingType::WorkerToCustomer, 1]] as [$type, $rating]) {
        WorkerCustomerRating::query()->create([
            'booking_id' => $booking->id, 'booking_type' => CleaningBooking::class, 'worker_id' => $worker->id,
            'customer_id' => $customer->id, 'rating_type' => $type->value, 'rating' => $rating,
        ]);
    }
    expect(Data::rating($worker->fresh()))->toBe(4.0)->and(Data::ratingCount($worker->fresh()))->toBe(1);
    Livewire::test(ListWorkers::class)->resetTableFilters()->assertCanSeeTableRecords([$worker]);
});

it('matches financial filters to actual account closure without reporting a trust failure', function (): void {
    $closed = dashboardWorker();
    CleaningWorkerDeposit::query()->create([
        'worker_id' => $closed->id, 'current_balance' => 0, 'debt_balance' => 0,
        'deposited_total' => 0, 'withdrawn_total' => 0, 'max_negative_balance' => 100,
        'is_active' => false,
    ]);
    expect(Data::fundingStatus($closed))->toBe('inactive')
        ->and(Data::dispatchReason($closed))->toBe('financial_account_closed');
    Livewire::test(ListWorkers::class)->resetTableFilters()->filterTable('financial_account_status', 'inactive')
        ->assertCanSeeTableRecords([$closed]);
});

it('attributes recorded assignment amounts only to their own worker and does not present completion as payment', function (): void {
    $worker = dashboardWorker(['total_completed_jobs' => 99]);
    $other = dashboardWorker();
    $legacy = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'completed', 'total_price' => 999000]);
    $legacy->workerAssignments()->create([
        'worker_id' => $worker->id, 'status' => 'completed', 'worker_amount' => '12345.00',
        'admin_margin_amount' => '2345.00', 'currency' => 'SYP',
    ]);
    $legacy->workerAssignments()->create([
        'worker_id' => $other->id, 'status' => 'completed', 'worker_amount' => '98765.00', 'currency' => 'SYP',
    ]);
    $daily = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'pending', 'property_type' => 'apartment', 'worker_id' => null]);
    $daily->forceFill(['contract_version' => 'v3'])->saveQuietly();
    $session = $daily->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->toDateString(), 'scheduled_time' => '09:00',
        'duration_hours' => 2, 'required_workers' => 2, 'status' => 'completed', 'payment_status' => 'pending',
    ]);
    $assignment = $session->workerAssignments()->create([
        'worker_id' => $worker->id, 'status' => 'completed', 'accepted_at' => now()->subHours(2),
        'work_started_at' => now()->subHour(), 'worker_amount' => '34567.00', 'currency' => 'SYP',
    ]);
    $session->workerAssignments()->create([
        'worker_id' => $other->id, 'status' => 'completed', 'worker_amount' => '77777.00', 'currency' => 'SYP',
    ]);
    $old = $daily->sessions()->create([
        'sequence' => 2, 'scheduled_date' => now()->subDay()->toDateString(), 'scheduled_time' => '09:00',
        'duration_hours' => 2, 'required_workers' => 1, 'status' => 'superseded',
    ]);
    $old->workerAssignments()->create([
        'worker_id' => $worker->id, 'status' => 'completed', 'worker_amount' => '88888.00', 'currency' => 'SYP',
    ]);
    // A historical parent projection must not be counted in addition to the daily execution.
    $daily->workerAssignments()->create([
        'worker_id' => $worker->id, 'status' => 'completed', 'worker_amount' => '66666.00', 'currency' => 'SYP',
    ]);
    $rows = collect(History::rows($worker, true))->keyBy('booking_id');
    expect($rows)->toHaveCount(2)
        ->and(History::completedCount($worker))->toBe(2)
        ->and($rows[$legacy->id]['recorded_amount'])->toBe('12345.00')
        ->and($rows[$legacy->id]['settlement_state'])->toBe('legacy')
        ->and($rows[$daily->id]['assignment_id'])->toBe($assignment->id)
        ->and($rows[$daily->id]['recorded_amount'])->toBe('34567.00')
        ->and($rows[$daily->id]['settled_entitlement'])->toBeNull()
        ->and($rows[$daily->id]['settlement_state'])->toBeIn(['unavailable', 'awaiting_settlement']);
    Livewire::test(ViewWorker::class, ['record' => $worker->getRouteKey()])
        ->set('workerSection', 'history')->assertSee($daily->booking_number)
        ->assertSee(CleaningBooking::displayNumber($daily->booking_number))
        ->assertSee(CleaningBookingResource::getUrl('view', ['record' => $daily->id]))
        ->assertSee(__('cleaning_admin.worker_workspace.booking_types.group'))
        ->assertDontSee(__('cleaning_admin.worker_workspace.assignment_id'))
        ->assertDontSee(__('cleaning_admin.worker_workspace.execution_id'))
        ->assertDontSee(__('cleaning_admin.worker_workspace.released'))
        ->set('workerSection', 'finance')->assertDontSee('12,345')->assertDontSee('34,567')
        ->assertDontSee('98765')->assertDontSee('77,777')->assertDontSee('88,888')->assertDontSee('66,666')->assertDontSee('999,000');
    $this->actingAs($other->user);
    expect(app(CleaningV3CashSettlementService::class)->workerEarning($assignment->id, $worker))->toBeNull();
    expect(fn () => app(CleaningV3CashSettlementService::class)->adminWorkerEarning($assignment->id, $worker))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('shows a meaningful empty booking history instead of empty cards', function (): void {
    $worker = dashboardWorker();
    Livewire::test(ViewWorker::class, ['record' => $worker->getRouteKey()])
        ->set('workerSection', 'history')
        ->assertSee(__('cleaning_admin.worker_workspace.no_history'))
        ->assertDontSee(__('cleaning_admin.worker_workspace.assignment_id'))
        ->assertDontSee(__('cleaning_admin.worker_workspace.execution_id'));
});

it('uses recorded booking decisions instead of stored worker percentages and scopes disputes to accepted work', function (): void {
    $worker = dashboardWorker(['acceptance_rate' => 99, 'cancellation_rate' => 99, 'open_disputes_count' => 99]);
    $other = dashboardWorker();
    $accepted = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'completed']);
    $accepted->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'completed']);
    $cancelled = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'cancelled']);
    $cancelled->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'cancelled', 'accepted_at' => now()]);
    $cancelled->rejections()->create(['worker_id' => $worker->id, 'rejected_at' => now()]);
    $rejected = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'pending']);
    $rejected->rejections()->create(['worker_id' => $worker->id, 'rejected_at' => now()]);
    $pending = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'pending']);
    $pending->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'pending']);
    $daily = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'completed', 'property_type' => 'apartment']);
    $daily->forceFill(['contract_version' => 'v3'])->saveQuietly();
    $daily->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'completed']);
    foreach (['completed', 'superseded'] as $index => $state) {
        $session = $daily->sessions()->create([
            'sequence' => $index + 1, 'scheduled_date' => now()->subDays($index)->toDateString(), 'scheduled_time' => '09:00',
            'duration_hours' => 2, 'required_workers' => 2, 'status' => $state,
        ]);
        $session->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'completed']);
        Dispute::query()->createQuietly([
            'booking_id' => $daily->id, 'booking_type' => $daily->getMorphClass(),
            'cleaning_booking_session_id' => $session->id, 'ticket_number' => 'QA-DISPUTE-'.$index,
            'description' => 'Demo issue', 'category' => 'other', 'status' => 'open',
        ]);
    }
    Dispute::query()->createQuietly([
        'booking_id' => $rejected->id, 'booking_type' => $rejected->getMorphClass(),
        'ticket_number' => 'QA-DISPUTE-REJECTED', 'description' => 'Unrelated issue', 'category' => 'other', 'status' => 'open',
    ]);
    $metrics = History::performance($worker);
    expect($metrics)->toMatchArray([
        'accepted' => 3, 'rejected' => 1, 'cancelled' => 1,
        'acceptance_rate' => 75.0, 'cancellation_rate' => 33.3, 'open_disputes' => 1,
    ]);
    expect(History::performance($other))->toMatchArray([
        'accepted' => 0, 'rejected' => 0, 'acceptance_rate' => null, 'cancellation_rate' => null, 'open_disputes' => 0,
    ]);
    $accepted->workerAssignments()->create(['worker_id' => $other->id, 'status' => 'cancelled', 'accepted_at' => now()]);
    expect(History::completedCount($worker))->toBe(2)
        ->and(History::completedCount($other))->toBe(0);
    Livewire::test(ViewWorker::class, ['record' => $worker->getRouteKey()])
        ->assertSee('75.0%')->assertSee('33.3%')
        ->assertSee(__('cleaning_admin.worker_workspace.accepted_rejected', $metrics))
        ->assertSee(__('cleaning_admin.worker_workspace.related_open_disputes'));
});

it('counts linked session commissions once and includes standalone session reservations in the shared capacity', function (): void {
    $worker = dashboardWorker();
    CleaningWorkerDeposit::query()->create([
        'worker_id' => $worker->id, 'current_balance' => 1000, 'debt_balance' => 0,
        'deposited_total' => 1000, 'withdrawn_total' => 0, 'max_negative_balance' => 1000, 'is_active' => true,
    ]);
    $legacy = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'worker_assigned']);
    $legacy->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'accepted', 'admin_margin_amount' => 40]);
    $aggregate = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'worker_assigned']);
    $parent = $aggregate->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'accepted', 'admin_margin_amount' => 150]);
    foreach ([['scheduled', 'accepted', 60], ['completed', 'completed', 90], ['superseded', 'accepted', 999]] as $index => [$sessionState, $assignmentState, $amount]) {
        $session = $aggregate->sessions()->create([
            'sequence' => $index + 1, 'scheduled_date' => now()->subDays($index)->toDateString(), 'scheduled_time' => '09:00',
            'duration_hours' => 2, 'required_workers' => 1, 'status' => $sessionState,
        ]);
        $assignment = $session->workerAssignments()->create([
            'worker_id' => $worker->id, 'status' => $assignmentState, 'admin_margin_amount' => $amount,
        ]);
        $assignment->forceFill(['cleaning_booking_worker_assignment_id' => $parent->id])->saveQuietly();
    }
    $standalone = \Tests\Support\HistoricalCleaningBookingFixture::create(['worker_id' => null, 'status' => 'worker_assigned']);
    $session = $standalone->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->toDateString(), 'scheduled_time' => '09:00',
        'duration_hours' => 2, 'required_workers' => 1, 'status' => 'scheduled',
    ]);
    $session->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'accepted', 'admin_margin_amount' => 25]);
    $other = dashboardWorker();
    $session->workerAssignments()->create(['worker_id' => $other->id, 'status' => 'accepted', 'admin_margin_amount' => 500]);
    $base = app(WorkerOrderSolvencyService::class)->workerCapacitySummary($worker);
    $execution = app(CleaningBookingSessionSolvencyService::class)->capacitySummary($worker);
    expect($base)->toMatchArray(['activeReservedCommission' => 125.0, 'activeSessionReservedCommission' => 85.0, 'availableCommissionCapacity' => 875.0])
        ->and($execution['activeReservedCommission'])->toBe(125.0)
        ->and($execution['availableCommissionCapacity'])->toBe(875.0)
        ->and(app(WorkerOrderSolvencyService::class)->workerCapacitySummary($worker, $aggregate->id)['activeReservedCommission'])->toBe(65.0);
});
