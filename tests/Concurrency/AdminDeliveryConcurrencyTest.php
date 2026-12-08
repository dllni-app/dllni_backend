<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Delivery\Models\DeliveryAssignmentAttempt;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\FinancialLedgerService;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Deliberately outside the RefreshDatabase/transaction-wrapped Pest suites. */
final class AdminDeliveryConcurrencyTest extends TestCase
{
    private const DATABASE = 'dllni_admin_delivery_qa_v3_20261205';

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('testing', app()->environment());
        self::assertSame('mysql', config('database.default'));
        self::assertContains(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost']);
        self::assertSame(self::DATABASE, DB::selectOne('SELECT DATABASE() AS db')->db);
        // Additive migrations on the dedicated synthetic schema only. Never refresh/drop.
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Queue::fake();
        Notification::fake();
        config(['delivery.pricing.default_currency' => 'SYP']);
        // Factory Faker uniqueness is process-local; this isolated schema is
        // deliberately retained across test runs, including nested factories.
        User::creating(static function (User $user): void {
            $user->email = 'delivery-qa-'.Str::uuid().'@example.test';
        });
    }

    public function test_duplicate_settlement_submission_has_exactly_one_credit_on_mysql(): void
    {
        $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $ledger = app(FinancialLedgerService::class);
        $account = $ledger->ensureAccount($company, 'SYP');
        $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 100.25, currency: 'SYP');
        $intent = (string) Str::uuid();
        $request = [
            'operation' => 'settlement', 'company' => $company->id, 'actor' => $admin->id,
            'intent' => $intent, 'expected' => '100.25', 'amount' => '10.25', 'evidence' => 'QA-ISSUER:'.$intent,
        ];
        $results = $this->race([$request, $request], fn () => DB::table('delivery_financial_accounts')->where('id', $account->id)->lockForUpdate()->first());
        self::assertSame(['ok', 'ok'], array_column($results, 'status'), json_encode($results));
        self::assertSame($results[0]['id'], $results[1]['id']);
        self::assertSame(1, DeliveryFinancialTransaction::query()->where('settlement_intent', $intent)->count());
        self::assertSame('90.00', $account->fresh()->current_balance);
        self::assertSame(2, $account->transactions()->count());
        $transaction = $account->transactions()->where('settlement_intent', $intent)->sole();
        self::assertSame('100.25', $transaction->balance_before);
        self::assertSame('90.00', $transaction->balance_after);
    }

    public function test_different_settlements_with_same_stale_balance_cannot_both_post(): void
    {
        $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $ledger = app(FinancialLedgerService::class);
        $account = $ledger->ensureAccount($company, 'SYP');
        $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 100.25, currency: 'SYP');
        $request = ['operation' => 'settlement', 'company' => $company->id, 'actor' => $admin->id, 'expected' => '100.25', 'amount' => '10.25'];
        $results = $this->race([
            [...$request, 'intent' => (string) Str::uuid(), 'evidence' => 'QA-ISSUER:'.Str::uuid()], [...$request, 'intent' => (string) Str::uuid(), 'evidence' => 'QA-ISSUER:'.Str::uuid()],
        ], fn () => DB::table('delivery_financial_accounts')->where('id', $account->id)->lockForUpdate()->first());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        self::assertSame('90.00', $account->fresh()->current_balance);
        self::assertSame(1, $account->transactions()->where('transaction_type', 'collection_credit')->count());
    }

    public function test_same_external_receipt_cannot_credit_two_companies_concurrently(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $ledger = app(FinancialLedgerService::class);
        $accounts = [];
        $requests = [];
        $receipt = 'QA-ISSUER:'.Str::uuid();
        foreach (range(1, 2) as $index) {
            $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
            $account = $ledger->ensureAccount($company, 'SYP');
            $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 100.25, currency: 'SYP');
            $accounts[] = $account->id;
            $requests[] = [
                'operation' => 'settlement', 'company' => $company->id, 'actor' => $admin->id,
                'intent' => (string) Str::uuid(), 'expected' => '100.25', 'amount' => '10.25',
                'evidence' => $index === 1 ? strtoupper($receipt) : strtolower($receipt),
            ];
        }
        $results = $this->race($requests, fn () => DB::table('delivery_financial_accounts')->whereIn('id', $accounts)->orderBy('id')->lockForUpdate()->get());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        self::assertSame(1, DeliveryFinancialTransaction::query()->where('settlement_evidence_key', hash('sha256', strtoupper($receipt)))->count());
        self::assertSame(1, DeliveryFinancialTransaction::query()->whereIn('account_id', $accounts)->where('transaction_type', 'collection_credit')->count());
        self::assertEquals(190.25, DB::table('delivery_financial_accounts')->whereIn('id', $accounts)->sum('current_balance'));
    }

    public function test_two_orders_cannot_be_accepted_concurrently_by_the_same_driver(): void
    {
        $company = DeliveryCompany::factory()->create();
        $driver = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
        $requests = [];
        foreach (range(1, 2) as $i) {
            $order = DeliveryOrder::factory()->create([
                'company_id' => $company->id, 'driver_id' => null, 'status' => 'offered',
            ]);
            $attempt = DeliveryAssignmentAttempt::query()->create([
                'order_id' => $order->id, 'driver_id' => $driver->id, 'attempt_no' => 1,
                'status' => 'open', 'offered_at' => now(), 'expires_at' => now()->addMinutes(5),
            ]);
            $requests[] = ['operation' => 'accept', 'driver' => $driver->id, 'attempt' => $attempt->id];
        }
        $results = $this->race($requests, fn () => DB::table('delivery_drivers')->where('id', $driver->id)->lockForUpdate()->first());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        self::assertSame(1, DeliveryOrder::query()->where('driver_id', $driver->id)->activeAssignment()->count());
        self::assertSame(1, DeliveryAssignmentAttempt::query()->whereIn('id', array_column($requests, 'attempt'))->where('status', 'accepted')->count());
    }

    public function test_pickup_and_assignment_recovery_cannot_both_succeed(): void
    {
        $company = DeliveryCompany::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $admin->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('delivery_orders.update', 'web'));
        $driver = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
        $order = DeliveryOrder::factory()->create([
            'company_id' => $company->id, 'driver_id' => $driver->id,
            'status' => 'in_progress',
            'accepted_at' => now()->subMinutes(5), 'started_at' => now()->subMinutes(3),
            'picked_up_at' => null,
        ])->fresh();
        $attempt = DeliveryAssignmentAttempt::query()->create([
            'order_id' => $order->id, 'driver_id' => $driver->id, 'attempt_no' => 1,
            'status' => 'accepted', 'offered_at' => now()->subMinutes(6),
            'expires_at' => now()->addMinutes(5), 'responded_at' => $order->accepted_at,
        ]);
        $common = ['order' => $order->id, 'driver' => $driver->id];
        $results = $this->race([
            [...$common, 'operation' => 'pickup'],
            [...$common, 'operation' => 'recover', 'actor' => $admin->id,
                'accepted_at' => $order->accepted_at->toIso8601String()],
        ], fn () => DB::table('delivery_orders')->where('id', $order->id)->lockForUpdate()->first());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        $order->refresh();
        self::assertSame('accepted', $attempt->fresh()->status);
        if ($results[0]['status'] === 'ok') {
            self::assertSame('picked_up', $order->status);
            self::assertEquals($driver->id, $order->driver_id);
            self::assertNotNull($order->picked_up_at);
            self::assertSame(0, $order->events()->where('payload->action', 'RECOVER_ASSIGNMENT')->count());
        } else {
            self::assertSame('searching_for_driver', $order->status);
            self::assertNull($order->driver_id);
            self::assertNull($order->picked_up_at);
            self::assertSame(1, $order->events()->where('payload->action', 'RECOVER_ASSIGNMENT')->count());
        }
    }

    public function test_duplicate_return_confirmation_preserves_one_custody_event(): void
    {
        $company = DeliveryCompany::factory()->create();
        $driver = DeliveryDriver::factory()->available()->create(['company_id' => $company->id]);
        $order = DeliveryOrder::factory()->create([
            'company_id' => $company->id, 'driver_id' => $driver->id,
            'status' => 'returning_to_merchant',
            'accepted_at' => now()->subHour(), 'picked_up_at' => now()->subMinutes(30),
            'returned_to_merchant_at' => null,
        ]);
        $request = ['operation' => 'return', 'order' => $order->id, 'driver' => $driver->id];
        $results = $this->race([$request, $request],
            fn () => DB::table('delivery_orders')->where('id', $order->id)->lockForUpdate()->first());
        self::assertSame(['ok', 'ok'], array_column($results, 'status'), json_encode($results));
        self::assertSame('returned_to_merchant', $order->fresh()->status);
        self::assertNotNull($order->fresh()->returned_to_merchant_at);
        self::assertSame(1, $order->events()->where('payload->action', 'RETURNED_TO_MERCHANT')->count());
        self::assertSame(0, DeliveryOrder::query()->where('driver_id', $driver->id)->activeAssignment()->count());
    }

    public function test_concurrent_dispute_decisions_post_one_penalty(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $company = DeliveryCompany::factory()->create(['financial_limit' => '10000.00']);
        $account = app(FinancialLedgerService::class)->ensureAccount($company, 'SYP');
        $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id, 'trust_score' => 100]);
        $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id,
            'status' => 'accepted', 'accepted_at' => now()]);
        $dispute = \App\Models\Dispute::query()->create([
            'booking_type' => 'delivery_order', 'booking_id' => $order->id,
            'ticket_number' => 'QA-'.Str::uuid(), 'description' => 'Synthetic race',
            'category' => 'other', 'status' => 'open',
        ]);
        $dispute->update(['status' => 'under_review']);
        $request = ['operation' => 'decide', 'actor' => $admin->id, 'dispute' => $dispute->id, 'resolution' => 'worker_penalty'];
        $results = $this->race([$request, $request],
            fn () => DB::table('disputes')->where('id', $dispute->id)->lockForUpdate()->first());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        self::assertSame(\App\Enums\DisputeStatus::Resolved, $dispute->fresh()->status);
        self::assertSame(90, (int) $driver->fresh()->trust_score);
        self::assertSame(0, (int) $driver->fresh()->open_disputes_count);
        self::assertSame(1, $dispute->trustLogs()->count());
        self::assertSame(1, $dispute->messages()->count());
        self::assertSame('25.00', $account->fresh()->current_balance);
        self::assertSame(1, $account->transactions()->where('transaction_type', 'dispute_penalty_debit')->count());
    }

    public function test_concurrent_alert_generation_and_resolution_preserve_lifecycle(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $company = DeliveryCompany::factory()->create();
        $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => null,
            'status' => 'stopped', 'stopped_at' => now()]);
        $alerts = fn () => \App\Models\SystemAlert::query()->where('booking_type', 'delivery_order')
            ->where('booking_id', $order->id)->where('alert_type', \App\Enums\AlertType::DeliveryDispatchExhausted->value);
        $request = ['operation' => 'generate_alert', 'order' => $order->id];
        $lock = fn () => DB::table('delivery_orders')->where('id', $order->id)->lockForUpdate()->first();
        $results = $this->race([$request, $request], $lock);
        self::assertSame(['ok', 'ok'], array_column($results, 'status'), json_encode($results));
        $alert = $alerts()->sole();
        self::assertSame(\App\Enums\SystemAlertStatus::New, $alert->status);
        $resolve = ['operation' => 'resolve_alert', 'alert' => $alert->id, 'actor' => $admin->id];
        $results = $this->race([$request, $resolve], $lock);
        self::assertSame(['ok', 'ok'], array_column($results, 'status'), json_encode($results));
        self::assertSame(\App\Enums\SystemAlertStatus::New, $alert->fresh()->status);
        self::assertSame(1, $alerts()->count());
        $order->update(['status' => 'searching_for_driver']);
        $results = $this->race([$request, $resolve], $lock);
        self::assertSame(['ok', 'ok'], array_column($results, 'status'), json_encode($results));
        self::assertSame(\App\Enums\SystemAlertStatus::Resolved, $alert->fresh()->status);
        self::assertNotNull($alert->fresh()->resolved_at);
        self::assertSame(1, $alerts()->count());
        $order->update(['status' => 'stopped']);
        $results = $this->race([$request, $request], $lock);
        self::assertSame(['ok', 'ok'], array_column($results, 'status'), json_encode($results));
        self::assertSame(2, $alerts()->count());
        self::assertSame(1, $alerts()->whereIn('status', ['new', 'acknowledged'])->count());
    }

    public function test_supermarket_handover_and_delivery_cancellation_are_mutually_exclusive(): void
    {
        $company = DeliveryCompany::factory()->create();
        $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
        $source = \Database\Factories\SmOrderFactory::new()->readyForPickup()->create([
            'picked_up_at' => null, 'store_handover_confirmed_at' => null,
        ]);
        $order = DeliveryOrder::factory()->create(['company_id' => $company->id,
            'driver_id' => $driver->id, 'source_type' => 'supermarket_order', 'source_id' => $source->id,
            'status' => 'in_progress', 'accepted_at' => now(), 'picked_up_at' => null]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $common = ['order' => $order->id, 'actor' => $admin->id];
        $results = $this->race([
            [...$common, 'operation' => 'handover', 'source' => $source->id],
            [...$common, 'operation' => 'cancel'],
        ], fn () => DB::table('delivery_orders')->where('id', $order->id)->lockForUpdate()->first());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        $source->refresh();
        $order->refresh();
        if ($results[0]['status'] === 'ok') {
            self::assertNotNull($source->store_handover_confirmed_at);
            self::assertSame('in_progress', $order->status);
            self::assertEquals($driver->id, $order->driver_id);
            self::assertSame(\Modules\Supermarket\Enums\SmOrderStatus::ReadyForPickup, $source->status);
        } else {
            self::assertNull($source->store_handover_confirmed_at);
            self::assertSame('cancelled', $order->status);
            self::assertSame(\Modules\Supermarket\Enums\SmOrderStatus::Cancelled, $source->status);
            self::assertSame(0, DeliveryOrder::query()->whereKey($order->id)->activeAssignment()->count());
        }
        self::assertNull($order->picked_up_at);
        self::assertNull($source->picked_up_at);
    }

    public function test_restaurant_pickup_and_delivery_cancellation_are_mutually_exclusive(): void
    {
        $company = DeliveryCompany::factory()->create();
        $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id]);
        $source = \Database\Factories\OrderFactory::new()->create([
            'order_type' => 'delivery', 'status' => 'ready_for_pickup', 'ready_for_pickup_at' => now(), 'picked_up_at' => null,
        ]);
        $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id,
            'source_type' => 'restaurant_order', 'source_id' => $source->id, 'status' => 'in_progress',
            'accepted_at' => now(), 'picked_up_at' => null]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $results = $this->race([
            ['operation' => 'pickup', 'order' => $order->id, 'driver' => $driver->id],
            ['operation' => 'cancel', 'order' => $order->id, 'actor' => $admin->id],
        ], fn () => DB::table('delivery_orders')->where('id', $order->id)->lockForUpdate()->first());
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['conflict', 'ok'], $statuses, json_encode($results));
        $source->refresh();
        $order->refresh();
        if ($results[0]['status'] === 'ok') {
            self::assertSame('picked_up', $order->status);
            self::assertSame(\Modules\Resturants\Enums\OrderStatus::PickedUp, $source->status);
            self::assertNotNull($source->picked_up_at);
            self::assertNotNull($order->picked_up_at);
        } else {
            self::assertSame('cancelled', $order->status);
            self::assertSame(\Modules\Resturants\Enums\OrderStatus::Cancelled, $source->status);
            self::assertNull($source->picked_up_at);
            self::assertNull($order->picked_up_at);
        }
        self::assertSame(1, $order->events()->whereIn('to_status', ['cancelled', 'picked_up'])->count());
    }

    private function race(array $requests, callable $holdRow): array
    {
        $gate = tempnam(sys_get_temp_dir(), 'delivery-race-gate-');
        unlink($gate);
        $files = [];
        $children = [];
        try {
            foreach ($requests as $request) {
                $ready = tempnam(sys_get_temp_dir(), 'delivery-race-ready-');
                unlink($ready);
                $files[] = $ready;
                $process = new Process([PHP_BINARY, __DIR__.'/admin_delivery_race_worker.php'], base_path(), ['APP_ENV' => 'testing']);
                $process->setTimeout(60);
                $process->setInput(json_encode([...$request, 'gate' => $gate, 'ready' => $ready], JSON_THROW_ON_ERROR));
                $process->start();
                $children[] = $process;
            }
            $deadline = microtime(true) + 20;
            do {
                clearstatcache();
                $ready = count(array_filter($files, 'is_file')) === count($files);
                if (! $ready) {
                    usleep(1000);
                }
            } while (! $ready && microtime(true) < $deadline);
            self::assertTrue($ready, 'Independent Laravel workers did not reach the barrier.');
            // Both independent connections start their service calls while the parent holds
            // the contested database row. Verify actual InnoDB waiting before release.
            DB::beginTransaction();
            try {
                $holdRow();
                touch($gate);
                $deadline = microtime(true) + 10;
                do {
                    $waits = (int) DB::selectOne(
                        "SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w
                         JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                         WHERE l.OBJECT_SCHEMA = ?", [self::DATABASE]
                    )->n;
                    if ($waits < 2) {
                        usleep(20000);
                    }
                } while ($waits < 2 && microtime(true) < $deadline);
                self::assertGreaterThanOrEqual(2, $waits, 'Both workers must contend on real MySQL locks.');
            } finally {
                DB::rollBack();
            }
            $results = [];
            foreach ($children as $child) {
                self::assertSame(0, $child->wait(), $child->getErrorOutput());
                $results[] = json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            return $results;
        } finally {
            foreach ($children as $child) {
                $child->stop();
            }
            foreach ([$gate, ...$files] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
