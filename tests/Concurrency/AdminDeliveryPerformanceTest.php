<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Filament\Company\Support\OperationalOrders;
use App\Filament\Pages\DeliveryOperationsHub;
use App\Filament\Pages\PlatformFinancialOperations;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryReconciliationService;
use Modules\Delivery\Services\DeliveryReportService;
use Modules\Delivery\Services\FinancialLedgerService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Local synthetic benchmark; all fixture rows are rolled back. No provider calls. */
final class AdminDeliveryPerformanceTest extends TestCase
{
    public function test_large_scoped_dashboard_queries(): void
    {
        self::assertSame('testing', app()->environment());
        self::assertSame('mysql', config('database.default'));
        self::assertContains(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost']);
        self::assertSame('dllni_admin_delivery_qa_v3_20261205', DB::selectOne('SELECT DATABASE() AS db')->db);
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
        User::creating(static function (User $user): void {
            $user->email = 'perf-'.Str::uuid().'@example.test';
        });
        DB::beginTransaction();
        try {
            $company = DeliveryCompany::factory()->create(['financial_limit' => '1000000.00']);
            $admin = User::factory()->create();
            $admin->assignRole(Role::findOrCreate('admin', 'web'));
            $this->actingAs($admin);
            $account = app(FinancialLedgerService::class)->ensureAccount($company, 'SYP');
            $prefix = 'PERF-'.Str::random(12).'-';
            $time = now()->subDay()->format('Y-m-d H:i:s');
            $source = \Database\Factories\SmOrderFactory::new()->completed()->create();
            $template = $source->getRawOriginal();
            unset($template['id']);
            $checkouts = [];
            $quotes = [];
            $merchants = [];
            for ($i = 0; $i < 2000; $i++) {
                $checkout = (string) Str::uuid();
                $quote = (string) Str::uuid();
                $reference = $prefix.$i;
                $checkouts[] = ['id' => $checkout, 'user_id' => $source->customer_id, 'section' => 'supermarket',
                    'purpose' => 'order', 'quote_id' => $quote, 'idempotency_key' => $reference,
                    'subject' => $reference, 'quote_fingerprint' => str_repeat('a', 64),
                    'amount' => '100.00', 'currency_id' => 1, 'state' => 'finalized', 'reservation_reference' => '{}',
                    'commerce_write_phase' => 'finalizing',
                    'exception_code' => $i === 2 ? 'DELIVERY_CANCELLATION_REFUND_REVIEW' : null,
                    'created_at' => $time, 'updated_at' => $time];
                $quotes[$reference] = ['id' => $quote, 'user_id' => $source->customer_id, 'section' => 'supermarket',
                    'cart_id' => $i + 1, 'cart_fingerprint' => str_repeat('b', 64), 'selection' => '{}',
                    'amounts' => json_encode(['deliveryFee' => $i === 1 ? '20.00' : '10.00']),
                    'expires_at' => $time, 'consumed_order_id' => null, 'created_at' => $time, 'updated_at' => $time];
                $merchants[] = [...$template, 'order_number' => $reference, 'payment_checkout_id' => $checkout,
                    'created_at' => $time, 'updated_at' => $time];
            }
            foreach (array_chunk($checkouts, 200) as $chunk) {
                DB::table('customer_payment_checkouts')->insert($chunk);
            }
            foreach (array_chunk($merchants, 100) as $chunk) {
                DB::table('sm_orders')->insert($chunk);
            }
            // The remaining rows are linked historical merchant orders without
            // electronic checkout evidence, never source-less deliveries.
            for ($start = 2000; $start < 10000; $start += 200) {
                $batch = [];
                for ($i = $start; $i < $start + 200; $i++) {
                    $batch[] = [...$template, 'order_number' => $prefix.$i,
                        'payment_checkout_id' => null,
                        'status' => $i < 5000 ? 'completed' : 'ready_for_pickup',
                        'created_at' => $time, 'updated_at' => $time];
                }
                DB::table('sm_orders')->insert($batch);
            }
            // Use the existing scoped write phase for synthetic fixture creation
            // and close it before read measurements; never disable SQL guards.
            foreach (array_chunk(array_column($checkouts, 'id'), 200) as $chunk) {
                DB::table('customer_payment_checkouts')->whereIn('id', $chunk)->update(['commerce_write_phase' => null]);
            }
            $sourceIds = DB::table('sm_orders')->where('order_number', 'like', $prefix.'%')->pluck('id', 'order_number');
            foreach ($quotes as $reference => &$quote) {
                // One intentionally missing consumed-order binding.
                $quote['consumed_order_id'] = $reference === $prefix.'0' ? null : $sourceIds[$reference];
            }
            unset($quote);
            foreach (array_chunk($quotes, 200) as $chunk) {
                DB::table('commerce_checkout_quotes')->insert(array_values($chunk));
            }
            $refund = (string) Str::uuid();
            DB::table('customer_payment_refunds')->insert(['id' => $refund, 'checkout_id' => $checkouts[3]['id'],
                'intent_key' => $refund, 'provider_idempotency_key' => $refund, 'amount' => '1.00', 'currency_id' => 1,
                'reason' => 'qa_fixture', 'state' => 'review_required', 'created_at' => $time, 'updated_at' => $time]);
            $deliveryTemplate = DeliveryOrder::factory()->make(['company_id' => $company->id, 'delivery_fee' => '10.00'])->getAttributes();
            for ($start = 0; $start < 10000; $start += 200) {
                $batch = [];
                for ($i = $start; $i < $start + 200; $i++) {
                    $status = $i < 5000 ? 'completed' : ($i % 5 === 0 ? 'stopped' : 'searching_for_driver');
                    $batch[] = [...$deliveryTemplate, 'order_number' => $prefix.$i, 'status' => $status,
                        'source_type' => 'supermarket_order',
                        'source_id' => $sourceIds[$prefix.$i],
                        'created_by_user_id' => $source->customer_id,
                        'completed_at' => $status === 'completed' ? $time : null,
                        'created_at' => $time, 'updated_at' => $time];
                }
                DB::table('delivery_orders')->insert($batch);
            }
            $completed = DeliveryOrder::query()->where('company_id', $company->id)->where('status', 'completed')->orderBy('id')->pluck('id');
            $balance = 0;
            foreach ($completed->chunk(200) as $chunk) {
                $rows = [];
                foreach ($chunk as $id) {
                    $rows[] = ['account_id' => $account->id, 'transaction_type' => 'order_fee_debit', 'direction' => 'debit',
                        'amount' => '10.00', 'balance_before' => $balance, 'balance_after' => $balance + 10,
                        'reference_type' => DeliveryOrder::class, 'reference_id' => $id, 'created_at' => $time, 'updated_at' => $time];
                    $balance += 10;
                }
                DB::table('delivery_financial_transactions')->insert($rows);
            }
            $account->forceFill(['current_balance' => $balance])->save();

            $count = 0;
            $sqlMs = 0.0;
            DB::listen(static function ($query) use (&$count, &$sqlMs): void { $count++; $sqlMs += $query->time; });
            $measure = static function (string $label, callable $work) use (&$count, &$sqlMs): mixed {
                $count = 0;
                $sqlMs = 0;
                $start = hrtime(true);
                $result = $work();
                fwrite(STDERR, json_encode(['benchmark' => $label, 'elapsed_ms' => round((hrtime(true) - $start) / 1e6, 1),
                    'queries' => $count, 'sql_ms' => round($sqlMs, 1)], JSON_THROW_ON_ERROR).PHP_EOL);
                return $result;
            };
            $report = $measure('reconciliation', fn () => app(DeliveryReconciliationService::class)->scan($company, 50, 'SYP'));
            self::assertSame(['quote_evidence_missing' => 1, 'quote_fee_mismatch' => 1, 'refund_review' => 1, 'refund_unresolved' => 1], $report['counts']);
            self::assertLessThan(350, $count, 'Payment evidence must be batched; no per-order lookups across 10,000 linked orders.');
            $page = new DeliveryOperationsHub();
            $page->companyFilter = (string) $company->id;
            $data = $measure('operations_hub', fn () => $page->getViewData());
            self::assertNotEmpty($data['overviewKpis']);
            $rows = $measure('attention_page', fn () => OperationalOrders::withAttentionReason(DeliveryOrder::query()
                ->where('company_id', $company->id), $company->id)->latest('id')->paginate(25));
            self::assertSame(10000, $rows->total());
            $report = $measure('period_report', fn () => app(DeliveryReportService::class)->platformSummary($company, 30));
            self::assertSame(10000, $report['performance']['counts']['created']);
            $finance = new PlatformFinancialOperations();
            $finance->focus = 'delivery';
            $finance->companyFilter = (string) $company->id;
            $finance->deliveryCurrency = 'SYP';
            $data = $measure('financial_statement', fn () => $finance->getViewData());
            self::assertSame(5000, $data['recentTransactions']->total());
        } finally {
            DB::rollBack();
        }
    }
}
