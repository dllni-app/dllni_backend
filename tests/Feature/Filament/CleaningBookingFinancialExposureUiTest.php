<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningBookings\Pages\ViewCleaningBooking;
use App\Filament\Pages\CleaningFinancialReport;
use App\Filament\Pages\CleaningSupervisorCashReport;
use App\Models\User;
use App\Models\Worker;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningBookingFinancialExposureService;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3DisplayFormatter;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    app()->setLocale('ar');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
});

it('distinguishes missing, empty, zero and exact V3 assignment amounts without legacy fallback', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'pending', 'property_type' => 'apartment']);
    $booking->forceFill(['contract_version' => 'v3'])->saveQuietly();
    $service = app(CleaningBookingFinancialExposureService::class);
    expect($service->v3AssignmentAmounts($booking))->toBeNull();
    $session = $booking->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 2,
        'coverage_status' => 'searching', 'status' => 'scheduled',
    ]);
    expect($service->v3AssignmentAmounts($booking)['total'])->toBeNull();
    $zero = $session->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted', 'worker_amount' => '0.00', 'currency' => 'SYP',
    ]);
    expect($service->v3AssignmentAmounts($booking)['total'])->toBe('0.00');
    $session->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted', 'worker_amount' => '12345.25', 'currency' => 'SYP',
    ]);
    $session->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted', 'worker_amount' => '9999.00', 'currency' => 'SYP', 'released_at' => now(),
    ]);
    $projection = $service->v3AssignmentAmounts($booking);
    expect($projection['total'])->toBe('12345.25')
        ->and($projection['executionId'])->toBe($session->id)
        ->and($projection['assignments'])->toHaveCount(2);
    $zero->forceFill(['currency' => 'USD'])->saveQuietly();
    expect($service->v3AssignmentAmounts($booking)['total'])->toBeNull();
});

it('selects the real execution and never restores retired cash collection actions', function (): void {
    config(['cleaning_v3_catalog.cash_settlement_enabled' => true]);
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create(['status' => 'pending', 'property_type' => 'apartment']);
    $booking->forceFill(['contract_version' => 'v3'])->saveQuietly();
    $session = $booking->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->addDay()->toDateString(), 'scheduled_time' => '09:00',
        'duration_hours' => 2, 'required_workers' => 1, 'status' => 'scheduled',
    ]);
    $booking->sessions()->create([
        'sequence' => 2, 'scheduled_date' => now()->subDay()->toDateString(), 'scheduled_time' => '09:00',
        'duration_hours' => 2, 'required_workers' => 1, 'status' => 'superseded',
    ]);
    $component = Livewire::test(ViewCleaningBooking::class, ['record' => $booking->id]);
    $component->assertActionVisible('reviewV3FundingRequirement')
        ->assertActionHidden('reviewV3CashSettlement')
        ->assertActionHidden('recordV3CashMovement')
        ->assertActionHidden('receiveV3SupervisorCash')
        ->mountAction('reviewV3FundingRequirement')
        ->assertActionDataSet(['visitId' => $session->id]);
    $session->forceFill(['status' => 'completed', 'supervision_mode' => 'worker'])->saveQuietly();
    $booking->forceFill(['status' => 'completed'])->saveQuietly();
    Livewire::test(ViewCleaningBooking::class, ['record' => $booking->id])
        ->assertActionVisible('reviewV3CashSettlement')
        ->assertActionHidden('recordV3CashMovement')
        ->assertActionHidden('receiveV3SupervisorCash')
        ->assertActionHidden('verifyV3SupervisorPresence');
    $session->forceFill(['supervision_mode' => 'supervisor'])->saveQuietly();
    Livewire::test(ViewCleaningBooking::class, ['record' => $booking->id])
        ->assertActionHidden('receiveV3SupervisorCash')
        ->assertActionVisible('verifyV3SupervisorPresence');

    $reader = User::factory()->create(['is_active' => true]);
    $reader->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $reader->givePermissionTo(Permission::findOrCreate('bookings.view', 'web'));
    $this->actingAs($reader);
    Livewire::test(ViewCleaningBooking::class, ['record' => $booking->id])
        ->assertActionHidden('reviewV3FundingRequirement')
        ->assertActionHidden('reviewV3CashSettlement')
        ->assertActionHidden('receiveV3SupervisorCash');
});

it('keeps operational margin and verified cash indicators separate and restricted in the existing financial report', function (): void {
    $reporting = app(CleaningOperationsReportingService::class);
    $cash = $reporting->verifiedCashForDay();
    $metrics = collect(Livewire::test(CleaningFinancialReport::class)->instance()->metrics)->keyBy('label');
    expect($metrics[__('cleaning_admin.booking_workspace.daily_margin')]['value'])
        ->toBe(CleaningV3DisplayFormatter::money($reporting->adminRevenueForDay()));
    expect($metrics[__('cleaning_admin.booking_workspace.daily_treasury')]['value'])
        ->toBe(CleaningV3DisplayFormatter::money($cash['treasuryCustomerCashSyp']));
    expect($metrics[__('cleaning_admin.booking_workspace.daily_supervisor_receipts')]['value'])
        ->toBe(CleaningV3DisplayFormatter::money($cash['supervisorCompanyReceiptsSyp']));

    $reader = User::factory()->create(['is_active' => true]);
    $reader->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $reader->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('bookings.view', 'web'));
    $this->actingAs($reader);
    $restricted = collect(Livewire::test(CleaningFinancialReport::class)->instance()->metrics);
    expect($restricted->where('scope', 'daily'))->toBeEmpty();
});

it('uses a single financial report with an authorized supervisor cash section', function (): void {
    $target = CleaningFinancialReport::getUrl(['section' => 'supervisors'], isAbsolute: false);
    $this->get(CleaningSupervisorCashReport::getUrl(isAbsolute: false))->assertRedirect($target);
    $this->get($target)->assertOk()->assertSee(__('cleaning_admin.booking_workspace.supervisor_cash'));
    Livewire::test(CleaningFinancialReport::class)->call('selectSection', 'supervisors')
        ->assertSet('section', 'supervisors');

    $reader = User::factory()->create(['is_active' => true]);
    $reader->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $reader->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('bookings.view', 'web'));
    $this->actingAs($reader);
    $this->get($target)->assertForbidden();
    $this->get(CleaningSupervisorCashReport::getUrl(isAbsolute: false))->assertForbidden();
    Livewire::test(CleaningFinancialReport::class)->call('selectSection', 'supervisors')->assertForbidden();
});

it('shows the exact V2 financial gap on the real booking detail page', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => CleaningBookingStatus::WorkerAssigned->value,
        'number_of_workers' => 1,
    ]);
    $details = $booking->property_details ?? [];
    $details['_time_period_v2'] = ['pricing' => ['totalPrice' => 150]];
    $booking->forceFill([
        'property_details' => $details,
        'base_price' => 150,
        'total_price' => 150,
        'admin_margin_amount' => 0,
    ])->saveQuietly();
    $booking->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id,
        'status' => CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value,
        'service_share_amount' => 150,
        'travel_fee' => 10,
        'admin_margin_amount' => 0,
        'worker_amount' => 160,
        'currency' => 'SYP',
    ]);

    $this->get(CleaningBookingResource::getUrl('view', ['record' => $booking], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('تحذير التسوية المالية')
        ->assertSee('فرق غير مموّل')
        ->assertSee('10.00');
});

it('shows only recorded execution assignment amounts in the V3 booking finance tab', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'status' => 'pending', 'property_type' => 'apartment', 'total_price' => 175000,
    ]);
    $booking->forceFill(['contract_version' => 'v3'])->saveQuietly();
    $session = $booking->sessions()->create([
        'sequence' => 1, 'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => '09:00', 'duration_hours' => 2, 'required_workers' => 2,
        'coverage_status' => 'searching', 'status' => 'scheduled',
    ]);
    $session->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted',
        'worker_amount' => '12345.00', 'currency' => 'SYP',
    ]);
    $session->workerAssignments()->create([
        'worker_id' => Worker::factory()->create()->id, 'status' => 'accepted',
        'worker_amount' => '999999.00', 'currency' => 'SYP', 'released_at' => now(),
    ]);

    $this->get(CleaningBookingResource::getUrl('view', ['record' => $booking], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee(__('cleaning_admin.booking_workspace.detail_finance'))
        ->assertSee(__('cleaning_admin.booking_workspace.assignment_explanation'))
        ->assertSee('175,000')
        ->assertSee('12,345')
        ->assertDontSee('999,999')
        ->assertDontSee('صافي مستحق العامل (بعد الهامش، يشمل التنقل)');
});


it('keeps historical UI fixtures unpaid without relaxing new booking admission', function (): void {
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create();
    expect($booking->payment_checkout_id)->toBeNull()
        ->and($booking->seed_reference)->toStartWith('HIST-')
        ->and(config('shamcash.cleaning_required'))->toBeTrue();

    $before = CleaningBooking::query()->count();
    expect(fn () => CleaningBooking::factory()->create())
        ->toThrow(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class, 'PAYMENT_REQUIRED');
    expect(CleaningBooking::query()->count())->toBe($before);
    \Illuminate\Support\Facades\Http::assertNothingSent();
});