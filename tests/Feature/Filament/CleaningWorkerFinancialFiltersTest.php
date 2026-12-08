<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Filament\Resources\Workers\Pages\ListWorkers;
use App\Filament\Resources\Workers\WorkerResource;
use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Models\CleaningWorkerDeposit;
use App\Models\User;
use App\Models\Worker;
use Livewire\Livewire;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $guardName = (string) config('auth.defaults.guard', 'web');
    Role::findOrCreate('admin', $guardName);

    $adminUser = User::factory()->create(['email' => 'cleaning-worker-filters-admin@example.com']);
    $adminUser->assignRole('admin');
    $this->actingAs($adminUser);
});

it('uses one worker workspace for typed and legacy workers without a worker-type filter', function (): void {
    $cleaner = createFinancialFilterWorker();
    $legacyUser = User::factory()->create(['module_type' => null]);
    $legacy = Worker::factory()->create(['user_id' => $legacyUser->id]);
    $otherUser = User::factory()->create(['module_type' => UserModuleType::DeliveryDriver->value]);
    $other = Worker::factory()->create(['user_id' => $otherUser->id]);
    $target = WorkerResource::getUrl('index', isAbsolute: false);
    expect(CleaningWorkerResource::shouldRegisterNavigation())->toBeFalse();
    $this->get(CleaningWorkerResource::getUrl('index', isAbsolute: false))->assertRedirect($target);
    $this->get($target)->assertOk();
    $workspace = Livewire::test(ListWorkers::class)
        ->resetTableFilters()
        ->assertCanSeeTableRecords([$cleaner, $legacy, $other]);
    expect($workspace->instance()->getTable()->getFilters())->not->toHaveKey('module_type')
        ->and($workspace->instance()->getTable()->getColumns())->not->toHaveKey('user.module_type');
    Livewire::test(ListWorkers::class)
        ->resetTableFilters()
        ->filterTable('financially_blocked', true)
        ->assertCanSeeTableRecords([$cleaner, $legacy])
        ->assertCanNotSeeTableRecords([$other]);
    Livewire::test(ListWorkers::class)->resetTableFilters()->set('activeTab', 'financially_blocked')
        ->assertCanSeeTableRecords([$cleaner, $legacy])->assertCanNotSeeTableRecords([$other]);
});

it('filters financially blocked workers independently from administrative suspension', function (): void {
    $blockedWorker = createFinancialFilterWorker();
    createFinancialFilterDeposit($blockedWorker, currentBalance: 100, debtBalance: 75, debtLimit: 50);

    $availableWorker = createFinancialFilterWorker();
    createFinancialFilterDeposit($availableWorker, currentBalance: 0, debtBalance: 25, debtLimit: 50);

    $suspendedButFinanciallyAvailableWorker = createFinancialFilterWorker(['is_suspended' => true]);
    createFinancialFilterDeposit($suspendedButFinanciallyAvailableWorker, currentBalance: 0, debtBalance: 0, debtLimit: 50);

    // A worker without a financial account has zero allowance under the current
    // per-worker financial model, so the worker is financially blocked.
    $workerWithoutDeposit = createFinancialFilterWorker();

    Livewire::test(ListWorkers::class)
        ->filterTable('financially_blocked', true)
        ->assertCanSeeTableRecords([$blockedWorker, $workerWithoutDeposit])
        ->assertCanNotSeeTableRecords([
            $availableWorker,
            $suspendedButFinanciallyAvailableWorker,
        ]);

    Livewire::test(ListWorkers::class)
        ->filterTable('financially_blocked', false)
        ->assertCanSeeTableRecords([
            $availableWorker,
            $suspendedButFinanciallyAvailableWorker,
        ])
        ->assertCanNotSeeTableRecords([$blockedWorker, $workerWithoutDeposit]);
});

it('filters workers by whether their current debt is greater than zero', function (): void {
    $workerWithDebt = createFinancialFilterWorker();
    createFinancialFilterDeposit($workerWithDebt, currentBalance: 100, debtBalance: 25, debtLimit: 50);

    $workerWithoutDebt = createFinancialFilterWorker();
    createFinancialFilterDeposit($workerWithoutDebt, currentBalance: 100, debtBalance: 0, debtLimit: 50);

    $workerWithoutDeposit = createFinancialFilterWorker();

    Livewire::test(ListWorkers::class)
        ->filterTable('has_debt', true)
        ->assertCanSeeTableRecords([$workerWithDebt])
        ->assertCanNotSeeTableRecords([$workerWithoutDebt, $workerWithoutDeposit]);

    Livewire::test(ListWorkers::class)
        ->filterTable('has_debt', false)
        ->assertCanSeeTableRecords([$workerWithoutDebt, $workerWithoutDeposit])
        ->assertCanNotSeeTableRecords([$workerWithDebt]);
});

it('filters workers by reserved commissions from active cleaning orders and combines with debt', function (): void {
    $workerWithReservedCommission = createFinancialFilterWorker();
    createFinancialFilterDeposit($workerWithReservedCommission, currentBalance: 100, debtBalance: 25, debtLimit: 50);

    $workerWithCompletedOrderCommission = createFinancialFilterWorker();
    createFinancialFilterDeposit($workerWithCompletedOrderCommission, currentBalance: 100, debtBalance: 25, debtLimit: 50);

    $workerWithZeroReservedCommission = createFinancialFilterWorker();
    createFinancialFilterDeposit($workerWithZeroReservedCommission, currentBalance: 100, debtBalance: 0, debtLimit: 50);

    $activeBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::InProgress->value,
    ]);
    $completedBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::Completed->value,
    ]);
    $zeroCommissionBooking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::InProgress->value,
    ]);

    createFinancialFilterAssignment($activeBooking, $workerWithReservedCommission, 250);
    createFinancialFilterAssignment($completedBooking, $workerWithCompletedOrderCommission, 250);
    createFinancialFilterAssignment($zeroCommissionBooking, $workerWithZeroReservedCommission, 0);

    Livewire::test(ListWorkers::class)
        ->filterTable('has_reserved_active_commission', true)
        ->assertCanSeeTableRecords([$workerWithReservedCommission])
        ->assertCanNotSeeTableRecords([$workerWithCompletedOrderCommission, $workerWithZeroReservedCommission]);

    Livewire::test(ListWorkers::class)
        ->filterTable('has_reserved_active_commission', false)
        ->assertCanSeeTableRecords([$workerWithCompletedOrderCommission, $workerWithZeroReservedCommission])
        ->assertCanNotSeeTableRecords([$workerWithReservedCommission]);

    Livewire::test(ListWorkers::class)
        ->filterTable('has_debt', true)
        ->filterTable('has_reserved_active_commission', true)
        ->assertCanSeeTableRecords([$workerWithReservedCommission])
        ->assertCanNotSeeTableRecords([$workerWithCompletedOrderCommission, $workerWithZeroReservedCommission]);
});

/** @param array<string, mixed> $attributes */
function createFinancialFilterWorker(array $attributes = []): Worker
{
    $workerUser = User::factory()->create([
        'module_type' => UserModuleType::CleaningWorker->value,
    ]);

    return Worker::factory()->create([
        'user_id' => $workerUser->id,
        ...$attributes,
    ]);
}

function createFinancialFilterDeposit(
    Worker $worker,
    float $currentBalance,
    float $debtBalance,
    float $debtLimit,
): CleaningWorkerDeposit {
    return CleaningWorkerDeposit::query()->create([
        'worker_id' => $worker->id,
        'current_balance' => $currentBalance,
        'debt_balance' => $debtBalance,
        'deposited_total' => $currentBalance,
        'withdrawn_total' => 0,
        'admin_revenue_withdrawn_total' => 0,
        'minimum_required' => 0,
        'max_negative_balance' => $debtLimit,
        'is_active' => true,
    ]);
}

function createFinancialFilterAssignment(
    CleaningBooking $booking,
    Worker $worker,
    float $adminMarginAmount,
): CleaningBookingWorkerAssignment {
    return CleaningBookingWorkerAssignment::query()->create([
        'cleaning_booking_id' => $booking->id,
        'worker_id' => $worker->id,
        'status' => CleaningBookingWorkerAssignmentStatus::InProgress->value,
        'service_share_amount' => 0,
        'travel_fee' => 0,
        'admin_margin_amount' => $adminMarginAmount,
        'worker_amount' => 0,
        'currency' => 'SYP',
    ]);
}
