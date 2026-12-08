<?php

declare(strict_types=1);

use App\Enums\SystemAlertStatus;
use App\Filament\Pages\PlatformFinancialOperations;
use App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany;
use App\Filament\Resources\DeliveryDisputes\Pages\ViewDeliveryDispute;
use App\Filament\Resources\DeliveryOrders\Pages\ViewDeliveryOrder;
use App\Filament\Resources\SystemAlerts\Pages\ViewSystemAlert;
use App\Models\Dispute;
use App\Models\SystemAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\FinancialLedgerService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    Queue::fake();
});

it('rejects direct invocation of every revoked delivery admin action without changing its record', function (string $name, string $permission): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('Customer Support', 'web'));
    foreach (['platform_delivery_operations.view', 'platform_delivery_operations.update',
        'delivery_companies.view', 'delivery_companies.update', 'platform_finance.view', 'platform_finance.update',
        'delivery_orders.update', 'system_alerts.view', 'system_alerts.update'] as $grant) {
        $actor->givePermissionTo(Permission::findOrCreate($grant, 'web'));
    }
    // Recovery retains its explicitly approved admin/owner role restriction.
    if ($name === 'recover_assignment') {
        $actor->assignRole(Role::findOrCreate('admin', 'web'));
    }
    $this->actingAs($actor);
    $company = DeliveryCompany::factory()->create();
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id,
        'driver_id' => $name === 'recover_assignment' ? $driver->id : null,
        'status' => $name === 'recover_assignment' ? 'accepted' : 'stopped',
        'accepted_at' => now()]);
    $dispute = Dispute::query()->create(['booking_type' => 'delivery_order', 'booking_id' => $order->id,
        'ticket_number' => 'QA-'.Str::uuid(), 'description' => 'Revocation fixture', 'category' => 'other',
        'status' => $name === 'decide' ? 'under_review' : 'open']);
    $alert = SystemAlert::query()->create(['booking_type' => 'delivery_order', 'booking_id' => $order->id,
        'alert_type' => 'delivery_dispatch_exhausted', 'severity' => 'high', 'status' => 'new',
        'payload' => ['generated_by' => 'delivery_operations']]);
    $account = app(FinancialLedgerService::class)->ensureAccount($company, 'SYP');
    if ($name === 'resume_dispatch') {
        $company->forceFill(['platform_dispatch_paused_at' => now(), 'platform_dispatch_pause_reason' => 'Fixture'])->save();
    }
    [$pageClass, $record, $arguments] = match ($name) {
        'retry_dispatch' => [ViewDeliveryOrder::class, $order, [$order]],
        'cancel' => [ViewDeliveryOrder::class, $order, [$order, ['cancel_reason' => 'Fixture']]],
        'recover_assignment' => [ViewDeliveryOrder::class, $order, [$order, ['reason' => 'Fixture',
            'expected_driver' => $driver->id, 'expected_accepted_at' => $order->accepted_at->toIso8601String()]]],
        'pause_dispatch', 'resume_dispatch' => [ViewDeliveryCompany::class, $company, [['reason' => 'Fixture']]],
        'record_collection' => [ViewDeliveryCompany::class, $company, [['amount' => '1.00', 'settlement_intent' => (string) Str::uuid(),
            'currency' => 'SYP', 'expected_balance' => '0.00', 'evidence_reference' => 'QA:REVOKED', 'evidence_reviewed' => true]]],
        'add_message' => [ViewDeliveryDispute::class, $dispute, [['body' => 'Fixture']]],
        'start_review' => [ViewDeliveryDispute::class, $dispute, [['reason' => 'Fixture']]],
        'decide' => [ViewDeliveryDispute::class, $dispute, [['resolution' => 'dismissed', 'reason' => 'Fixture']]],
        'acknowledge' => [ViewSystemAlert::class, $alert, [$alert]],
        'resolve' => [ViewSystemAlert::class, $alert, [$alert, ['resolution_note' => 'Fixture']]],
    };
    $component = Livewire::test($pageClass, ['record' => $record->getRouteKey()])
        ->assertActionVisible($name);
    $page = $component->instance();
    $actions = (new ReflectionMethod($page, 'getHeaderActions'))->invoke($page);
    $callback = collect($actions)->first(fn ($action) => $action->getName() === $name)->getActionFunction();
    $before = $record->fresh()->getRawOriginal();
    $auditBefore = \Spatie\Activitylog\Models\Activity::query()->count();
    $messagesBefore = $dispute->messages()->count();
    if ($name === 'recover_assignment') {
        $actor->removeRole('admin');
    }
    $actor->revokePermissionTo($permission);
    expect(fn () => $callback(...$arguments))->toThrow(HttpException::class);
    expect($record->fresh()->getRawOriginal())->toBe($before)
        ->and($account->fresh()->current_balance)->toBe('0.00')
        ->and($account->transactions()->count())->toBe(0)
        ->and($dispute->messages()->count())->toBe($messagesBefore)
        ->and(\Spatie\Activitylog\Models\Activity::query()->count())->toBe($auditBefore);
})->with([
    ['retry_dispatch', 'platform_delivery_operations.update'],
    ['cancel', 'platform_delivery_operations.update'],
    ['recover_assignment', 'delivery_orders.update'],
    ['pause_dispatch', 'delivery_companies.update'],
    ['resume_dispatch', 'delivery_companies.update'],
    ['record_collection', 'platform_finance.update'],
    ['add_message', 'platform_delivery_operations.update'],
    ['start_review', 'platform_delivery_operations.update'],
    ['decide', 'platform_delivery_operations.update'],
    ['acknowledge', 'system_alerts.update'],
    ['resolve', 'system_alerts.update'],
]);

it('rejects stale finance page invocations after explicit permission revocation', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('Accountant', 'web'));
    foreach (['platform_finance.view', 'platform_finance.update'] as $grant) {
        $actor->givePermissionTo(Permission::findOrCreate($grant, 'web'));
    }
    $this->actingAs($actor);
    $page = Livewire::test(PlatformFinancialOperations::class)->instance();
    $actor->revokePermissionTo('platform_finance.update');
    expect(fn () => $page->exportDeliveryStatement())->toThrow(HttpException::class);
    expect(fn () => $page->reviewPaymentException('checkout', '1'))->toThrow(HttpException::class);
    $actor->revokePermissionTo('platform_finance.view');
    expect(fn () => $page->scanDeliveryReconciliation())->toThrow(HttpException::class);
});
