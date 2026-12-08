<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Jobs\FinalizePaidCheckoutJob;
use App\Models\User;
use App\Services\Payments\CustomerPaymentRecovery;
use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\PaidCheckoutFinalizer;
use App\Services\Payments\PaymentCheckoutDomain;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\PaymentRefundExecutor;
use App\Services\Payments\PaymentRefundService;
use App\Services\Payments\ShamCashJweService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class CustomerPaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private User $customer;

    private PaymentTestDomain $domain;

    private string $quote;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'shamcash.checkout_enabled' => true,
            'shamcash.sandbox_enabled' => true,
            'shamcash.commerce_required' => false,
            'shamcash.refunds_enabled' => false,
            'shamcash.reconciliation_enabled' => false,
            'shamcash.sandbox.base_url' => 'https://sandbox.example.test',
            'shamcash.sandbox.api_host' => 'sandbox.example.test',
            'shamcash.sandbox.payment_host' => 'checkout.example.test',
            'shamcash.sandbox.agent_key' => 'test-agent',
            'shamcash.sandbox.encryption_key' => self::KEY,
            'shamcash.sandbox.callback_url' => 'https://dllni.example.test/api/webhooks/shamcash',
            'shamcash.sandbox.redirect_url' => 'https://dllni.example.test/payments/shamcash/return',
            'telescope.enabled' => false,
            'services.dallelni_search.meal_index_enabled' => false,
        ]);
        Http::preventStrayRequests();
        $this->freezeTime();
        $this->customer = User::factory()->create();
        $this->quote = (string) Str::uuid();
        $this->domain = new PaymentTestDomain;
        app()->instance('customer-payment.domain.restaurant', $this->domain);
        Sanctum::actingAs($this->customer);
    }

    public function test_duplicate_initiation_reuses_same_bill_and_url_is_encrypted(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $b = $this->start();
        self::assertSame($a, $b);
        self::assertSame('awaiting_payment', $a['state']);
        self::assertSame('12.30', $a['amount']);
        self::assertStringStartsWith('https://checkout.example.test/', $a['paymentUrl']);
        self::assertNotSame($a['paymentUrl'], $this->attempt($a)->payment_url);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('customer_payment_checkouts', 1);
        $this->assertDatabaseCount('customer_payment_attempts', 1);
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->expectException(ConflictHttpException::class);
        $this->start((string) Str::uuid());
    }

    public function test_new_key_and_quote_cannot_bypass_unresolved_subject(): void
    {
        $this->fakeBill();
        $this->start();
        $this->expectException(ConflictHttpException::class);
        $this->start((string) Str::uuid(), 'payment-key-000002');
    }

    public function test_outer_rollback_never_sends_provider_bill(): void
    {
        $this->fakeBill();
        DB::beginTransaction();
        try {
            $a = $this->start();
            self::assertNull($a['paymentUrl']);
            Http::assertNothingSent();
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('customer_payment_checkouts', 0);
        $this->assertDatabaseCount('customer_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_callback_is_durable_deduplicated_and_finalization_replays_receipt(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a);
        $this->webhook($a);
        \Illuminate\Support\Facades\Queue::assertNotPushed(FinalizePaidCheckoutJob::class);
        $this->assertDatabaseCount('customer_payment_events', 1);
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        self::assertSame('completed', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']);
        self::assertNotNull($receipt);
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        self::assertSame('9007199254740993', $this->attempt($a)->provider_tran_id);
        self::assertSame('completed', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
    }

    public function test_owner_status_recovers_persisted_callback_without_scheduler_or_queue(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a, inline: false);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/user/payments/'.$a['checkoutId'])->assertNotFound();
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/user/payments/'.$a['checkoutId'])->assertOk()
            ->assertJsonPath('data.state', 'completed');
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        \Illuminate\Support\Facades\Queue::assertNotPushed(FinalizePaidCheckoutJob::class);
        Http::assertSentCount(1);
    }

    public function test_paid_event_arriving_before_create_response_waits_for_mapping(): void
    {
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);
            $attempt = DB::table('customer_payment_attempts')->where('bill_no', $payload['billNo'])->first();
            $a = ['checkoutId' => $attempt->checkout_id];
            $this->webhook($a);
            $this->processEvents();
            self::assertSame('pending', DB::table('customer_payment_events')->first()->state);
            self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));

            return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                'billNo' => $payload['billNo'], 'statusId' => 1, 'tranId' => null, 'amount' => '12.30',
                'currencyId' => 2, 'refunds' => [], 'paymentUrl' => 'https://checkout.example.test/pay',
            ]]);
        }]);
        $a = $this->start();
        self::assertSame('completed', $a['state']);
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
    }

    public function test_mismatched_create_amount_quarantines_pending_event_until_authoritative_recovery(): void
    {
        $this->fakeBill(amount: '99.00');
        $a = $this->start();
        self::assertSame('payment_unknown', $a['state']);
        self::assertNull($a['paymentUrl']);
        $this->webhook($a);
        $this->processEvents();
        self::assertSame('pending', DB::table('customer_payment_events')->first()->state);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        Http::assertSentCount(1);
    }

    public function test_duplicate_provider_bill_error_is_unknown_and_never_reissues(): void
    {
        Http::fake(['*' => Http::response(['result' => 1704, 'succeeded' => false, 'data' => null])]);
        $a = $this->start();
        self::assertSame('payment_unknown', $a['state']);
        self::assertSame($a, $this->start());
        Http::assertSentCount(1);
        $this->assertDatabaseCount('customer_payment_attempts', 1);
    }

    public function test_fallback_is_not_called_early_and_only_claimed_once(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $attempt = $this->attempt($a);
        $this->service()->fallback($attempt->id);
        Http::assertSentCount(1);
        $this->travel(11)->minutes();
        $this->service()->fallback($attempt->id);
        $this->service()->fallback($attempt->id);
        Http::assertSentCount(2);
        self::assertSame('requires_reconciliation', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        self::assertNotNull($this->attempt($a)->fallback_claimed_at);
    }

    public function test_missing_callback_is_recovered_from_authoritative_bill_status(): void
    {
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);
            $paid = str_ends_with($request->url(), '/getBillInfo');

            return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                'billNo' => $payload['billNo'], 'statusId' => $paid ? 4 : 1,
                'tranId' => $paid ? 12345 : null, 'amount' => '12.30', 'currencyId' => 2,
                'refunds' => [], 'paymentUrl' => 'https://checkout.example.test/pay',
            ]]);
        }]);
        $a = $this->start();
        $this->travel(11)->minutes();
        app(CustomerPaymentRecovery::class)->run();
        self::assertSame('completed', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        app(CustomerPaymentRecovery::class)->run();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
    }

    public function test_interrupted_fallback_is_durable_and_callback_can_resolve_it(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->travel(11)->minutes();
        DB::table('customer_payment_attempts')->where('checkout_id', $a['checkoutId'])
            ->update(['fallback_claimed_at' => now()->subMinutes(3)]);
        app(CustomerPaymentRecovery::class)->run();
        self::assertSame('FALLBACK_INTERRUPTED', $this->service()->status($this->customer->id, $a['checkoutId'])['exceptionCode']);
        Http::assertSentCount(1);
        $this->webhook($a);
        app(CustomerPaymentRecovery::class)->run();
        self::assertSame('completed', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
    }

    public function test_same_provider_transaction_cannot_pay_second_checkout(): void
    {
        $this->fakeBill();
        $first = $this->start();
        $this->webhook($first);
        $this->processEvents();
        app(PaidCheckoutFinalizer::class)->finalize($first['checkoutId']);
        $second = $this->start((string) Str::uuid(), 'payment-key-000002');
        $this->webhook($second);
        $this->processEvents();
        self::assertSame('requires_reconciliation', $this->service()->status($this->customer->id, $second['checkoutId'])['state']);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($second['checkoutId']));
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
    }

    public function test_recovery_does_not_poll_when_mapped_callback_exists(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a);
        $this->travel(11)->minutes();
        $this->service()->fallback($this->attempt($a)->id);
        Http::assertSentCount(1);
        app(CustomerPaymentRecovery::class)->run();
        self::assertSame('completed', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        Http::assertSentCount(1);
    }

    public function test_refunded_provider_evidence_is_not_promoted_by_stale_paid_callback(): void
    {
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);
            $lookup = str_ends_with($request->url(), '/getBillInfo');

            return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                'billNo' => $payload['billNo'], 'statusId' => $lookup ? 5 : 1,
                'tranId' => $lookup ? 9007199254740993 : null, 'amount' => '12.30', 'currencyId' => 2,
                'refunds' => $lookup ? [['tranId' => 12345, 'amount' => '1.00']] : [],
                'paymentUrl' => 'https://checkout.example.test/pay',
            ]]);
        }]);
        $a = $this->start();
        $this->travel(11)->minutes();
        $this->service()->fallback($this->attempt($a)->id);
        self::assertSame('partially_refunded', $this->attempt($a)->state);
        $this->webhook($a);
        $this->processEvents();
        self::assertSame('partially_refunded', $this->attempt($a)->state);
        self::assertSame(5, (int) $this->attempt($a)->provider_status);
        self::assertSame('requires_reconciliation', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->assertDatabaseHas('customer_payment_events', ['state' => 'quarantined']);
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
    }

    public function test_expiry_releases_once_late_paid_event_cannot_create_order(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a, 3, null);
        $this->webhook($a, 3, null);
        $this->processEvents();
        self::assertSame(1, $this->domain->released);
        self::assertSame('expired_unpaid', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        $this->webhook($a);
        $this->processEvents();
        self::assertSame('requires_reconciliation', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        self::assertSame('paid', $this->attempt($a)->state);
        self::assertSame('9007199254740993', $this->attempt($a)->provider_tran_id);
        self::assertSame(1, $this->domain->released);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
    }

    public function test_paid_then_expired_never_downgrades_paid_or_finalizes_conflict(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a, inline: false);
        $this->webhook($a, 3, null, inline: false);
        $this->processEvents();
        self::assertSame('paid', $this->attempt($a)->state);
        self::assertSame('requires_reconciliation', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        self::assertSame(0, $this->domain->released);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
    }

    public function test_expiry_preserves_holds_when_a_paid_callback_is_already_in_the_inbox(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a, 3, null, inline: false);
        $this->webhook($a, inline: false);
        $this->processEvents();

        self::assertSame('9007199254740993', $this->attempt($a)->provider_tran_id);
        self::assertSame('requires_reconciliation', $this->service()->status($this->customer->id, $a['checkoutId'])['state']);
        self::assertSame(0, $this->domain->released);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
    }

    public function test_failed_finalization_rolls_back_domain_write_and_recovers_without_new_bill(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->domain->badAllocation = true;
        $this->webhook($a);
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseHas('customer_payment_checkouts', ['id' => $a['checkoutId'], 'state' => 'paid_pending_finalization', 'finalization_attempts' => 1]);
        $this->domain->badAllocation = false;
        $this->travel(3)->minutes();
        self::assertNotNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        Http::assertSentCount(1);
    }

    public function test_scheduled_recovery_completes_paid_checkout_once_after_finalization_delay(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->domain->badAllocation = true;
        $this->webhook($a);
        $pending = $this->service()->status($this->customer->id, $a['checkoutId']);
        self::assertSame('paid_pending_finalization', $pending['state']);
        self::assertNull($pending['paymentUrl']);
        self::assertNull($pending['receipt']);
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);

        $this->domain->badAllocation = false;
        $this->travel(3)->minutes();
        app(CustomerPaymentRecovery::class)->run();
        $done = $this->service()->status($this->customer->id, $a['checkoutId']);
        self::assertSame('completed', $done['state']);
        self::assertNotNull($done['receipt']);
        self::assertNull($done['paymentUrl']);

        app(CustomerPaymentRecovery::class)->run();
        self::assertSame($done, $this->service()->status($this->customer->id, $a['checkoutId']));
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('customer_payment_attempts', 1);
        Http::assertSentCount(1);
    }

    public function test_wrong_bill_or_currency_cannot_authorize_checkout(): void
    {
        foreach (['bill', 'currency'] as $mismatch) {
            Http::fake(['https://sandbox.example.test/*' => function (Request $request) use ($mismatch) {
                $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);

                return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                    'billNo' => $mismatch === 'bill' ? 'unrelated-test-bill' : $payload['billNo'],
                    'statusId' => 1, 'tranId' => null, 'amount' => '12.30',
                    'currencyId' => $mismatch === 'currency' ? 1 : 2,
                    'refunds' => [], 'paymentUrl' => 'https://checkout.example.test/pay',
                ]]);
            }]);
            // Separate synthetic cart owner for each independent mismatch.
            $this->customer = User::factory()->create();
            Sanctum::actingAs($this->customer);
            $a = $this->start((string) Str::uuid());
            self::assertSame('payment_unknown', $a['state']);
            self::assertNull($a['paymentUrl']);
            self::assertSame('CREATE_OUTCOME_UNKNOWN', $a['exceptionCode']);
            $this->webhook($a);
            $this->processEvents();
            self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
            self::assertFalse((bool) $this->attempt($a)->mapping_verified);
        }

        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseCount('customer_payment_attempts', 2);
    }

    public function test_zero_total_has_no_provider_bill_and_requires_domain_finalization(): void
    {
        Http::fake();
        $this->domain->amount = '0.00';
        $a = $this->start();
        self::assertSame('completed', $a['state']);
        self::assertNull($a['attemptId']);
        self::assertNotNull(app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->assertDatabaseCount('customer_payment_attempts', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        Http::assertNothingSent();
    }

    public function test_refund_reservation_is_idempotent_and_capped_by_allocation(): void
    {
        $this->fakeBill();
        $a = $this->start();
        $this->webhook($a);
        $this->processEvents();
        app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']);
        $allocation = DB::table('customer_payment_allocations')->first();
        $refunds = app(PaymentRefundService::class);
        $id = $refunds->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        self::assertSame($id, $refunds->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel'));
        $this->assertDatabaseCount('customer_payment_refunds', 1);
        $status = $this->service()->status($this->customer->id, $a['checkoutId']);
        self::assertSame('refund_pending', $status['refundState']);
        self::assertSame('7.00', $status['refundPendingAmount']);
        self::assertSame('0.00', $status['refundedAmount']);
        Http::assertSentCount(1); // reservation does not send refund
        $this->expectException(ConflictHttpException::class);
        $refunds->reserve($a['checkoutId'], $allocation->id, '5.31', 'refund-intent-0002', 'cancel');
    }

    public function test_refund_execution_requires_independent_transaction_matching_and_preserves_receipt(): void
    {
        $rows = $requests = [];
        $mode = 'success';
        [$a, $allocation, $receipt] = $this->refundFixture($rows, $requests, $mode);
        $refunds = app(PaymentRefundService::class);
        $id = $refunds->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        $executor = app(PaymentRefundExecutor::class);
        $executor->run();
        self::assertSame([], $requests);
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        DB::beginTransaction();
        try {
            $executor->execute($id);
            self::assertSame([], $requests);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'reserved', 'execution_attempts' => 0]);
        $executor->execute($id);
        $executor->execute($id);
        self::assertCount(1, $requests);
        self::assertSame('refund-'.$id, $requests[0]['idempotencyKey']);
        self::assertSame('7.00', \App\Services\Payments\ShamCashAmount::normalize((string) $requests[0]['amount']));
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'submitted', 'provider_tran_id' => '9007199254740994']);
        $this->getJson('/api/v1/user/payments/pending')->assertOk()->assertJsonCount(1, 'data');
        self::assertSame('0.00', $this->service()->status($this->customer->id, $a['checkoutId'])['refundedAmount']);
        config(['shamcash.reconciliation_enabled' => true]);
        $reconciliation = app(PaymentReconciliationService::class);
        self::assertSame(2, $reconciliation->run());
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'confirmed']);
        $status = $this->service()->status($this->customer->id, $a['checkoutId']);
        self::assertSame('partially_refunded', $status['refundState']);
        self::assertSame('7.00', $status['refundedAmount']);
        self::assertSame($receipt, $status['receipt']);
        $second = $refunds->reserve($a['checkoutId'], $allocation->id, '5.30', 'refund-intent-0002', 'cancel');
        $executor->run();
        self::assertCount(2, $requests);
        self::assertSame('refund-'.$second, $requests[1]['idempotencyKey']);
        self::assertSame(1, $reconciliation->run());
        self::assertSame(0, $reconciliation->run());
        $executor->run();
        self::assertCount(2, $requests);
        $this->assertDatabaseCount('customer_payment_provider_transactions', 3);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $second, 'state' => 'confirmed']);
        $status = $this->service()->status($this->customer->id, $a['checkoutId']);
        self::assertSame('refunded', $status['refundState']);
        self::assertSame('12.30', $status['refundedAmount']);
        self::assertSame('completed', $status['state']);
        self::assertSame($receipt, $status['receipt']);
        $this->webhook($a);
        $this->processEvents();
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']));
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        $other = $this->start((string) Str::uuid(), 'payment-key-000002');
        $this->webhook($other, 4, 9007199254740994);
        $this->processEvents();
        $this->assertDatabaseHas('customer_payment_checkouts', [
            'id' => $other['checkoutId'], 'state' => 'requires_reconciliation',
            'exception_code' => 'CONTRADICTORY_PAYMENT_EVIDENCE',
        ]);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($other['checkoutId']));
    }

    public function test_lost_refund_response_uses_original_key_and_never_matches_by_amount(): void
    {
        $rows = $requests = [];
        $mode = 'lost';
        [$a, $allocation] = $this->refundFixture($rows, $requests, $mode);
        $id = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        $executor = app(PaymentRefundExecutor::class);
        $executor->execute($id);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'unknown', 'provider_tran_id' => null]);
        self::assertSame(2, app(PaymentReconciliationService::class)->run());
        $this->assertDatabaseHas('customer_payment_provider_transactions', ['tran_id' => 9007199254740994, 'state' => 'unmatched']);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'unknown']);
        $executor->run();
        self::assertCount(1, $requests);
        $this->travel(3)->minutes();
        $mode = 'success';
        $executor->run();
        self::assertCount(2, $requests);
        self::assertSame($requests[0], $requests[1]);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'confirmed', 'execution_attempts' => 2]);
        $this->assertDatabaseCount('customer_payment_provider_transactions', 2);
    }

    public function test_refund_mismatch_remains_reserved_for_review(): void
    {
        $rows = $requests = [];
        $mode = 'mismatch';
        [$a, $allocation] = $this->refundFixture($rows, $requests, $mode);
        $id = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        app(PaymentRefundExecutor::class)->execute($id);
        self::assertSame(2, app(PaymentReconciliationService::class)->run());
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'review_required', 'exception_code' => 'PROVIDER_REFUND_MISMATCH']);
        $this->assertDatabaseHas('customer_payment_provider_transactions', ['tran_id' => 9007199254740994, 'state' => 'conflict']);
        $status = $this->service()->status($this->customer->id, $a['checkoutId']);
        self::assertSame('7.00', $status['refundPendingAmount']);
        self::assertSame('0.00', $status['refundedAmount']);
        app(PaymentRefundExecutor::class)->run();
        self::assertCount(1, $requests);
    }

    public function test_interrupted_refund_claim_is_recovered_without_changing_key(): void
    {
        $rows = $requests = [];
        $mode = 'success';
        [$a, $allocation] = $this->refundFixture($rows, $requests, $mode);
        $id = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        DB::table('customer_payment_refunds')->where('id', $id)->update([
            'state' => 'executing', 'execution_attempts' => 1, 'execution_claimed_at' => now()->subMinutes(3),
        ]);
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        app(PaymentRefundExecutor::class)->run();
        self::assertCount(1, $requests);
        self::assertSame('refund-'.$id, $requests[0]['idempotencyKey']);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'submitted', 'execution_attempts' => 2]);
    }

    public function test_rejected_refund_and_rotated_provider_account_do_not_issue_new_keys(): void
    {
        $rows = $requests = [];
        $mode = 'rejected';
        [$a, $allocation] = $this->refundFixture($rows, $requests, $mode);
        $id = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        $executor = app(PaymentRefundExecutor::class);
        $executor->run();
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'review_required', 'exception_code' => 'REFUND_PROVIDER_REJECTED']);
        $executor->run();
        self::assertCount(1, $requests);
        self::assertSame('7.00', $this->service()->status($this->customer->id, $a['checkoutId'])['refundPendingAmount']);
        $next = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '1.00', 'refund-intent-0002', 'cancel');
        config(['shamcash.sandbox.agent_key' => 'different-test-agent']);
        $executor->execute($next);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $next, 'state' => 'review_required', 'exception_code' => 'REFUND_PROVIDER_ACCOUNT_MISMATCH']);
        self::assertCount(1, $requests);
    }

    public function test_invalid_transaction_page_does_not_advance_cursor_or_confirm_refund(): void
    {
        $rows = $requests = [];
        $mode = 'success';
        [$a, $allocation] = $this->refundFixture($rows, $requests, $mode);
        $id = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        app(PaymentRefundExecutor::class)->run();
        $mode = 'bad_page';
        try {
            app(PaymentReconciliationService::class)->run();
            self::fail('Malformed cursor must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('INVALID_TRANSACTION_CURSOR', $e->getMessage());
        }
        $this->assertDatabaseCount('customer_payment_provider_transactions', 0);
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'submitted']);
        $mode = 'success';
        self::assertSame(2, app(PaymentReconciliationService::class)->run());
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'confirmed']);
    }

    public function test_authorized_exception_review_matches_only_existing_bound_refund_evidence(): void
    {
        $rows = $requests = [];
        $mode = 'success';
        [$a, $allocation, $receipt] = $this->refundFixture($rows, $requests, $mode);
        $id = app(PaymentRefundService::class)->reserve($a['checkoutId'], $allocation->id, '7.00', 'refund-intent-0001', 'cancel');
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        app(PaymentRefundExecutor::class)->run();
        $refund = DB::table('customer_payment_refunds')->where('id', $id)->sole();
        $this->assertDatabaseHas('customer_payment_refunds', ['id' => $id, 'state' => 'submitted']);
        // Simulate a durable provider observation acquired before a worker
        // could finish its local matching transaction.
        DB::table('customer_payment_provider_transactions')->insert([
            'provider_account' => $refund->provider_account, 'tran_id' => $refund->provider_tran_id,
            'bill_no' => $this->attempt($a)->bill_no, 'tran_type_id' => 2, 'currency_id' => 2,
            'amount' => '7.00', 'state' => 'unmatched', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        Sanctum::actingAs($admin);
        $result = app(\App\Services\Payments\PaymentExceptionReview::class)->review('refund', $id, 'FIN-TEST-MATCH');
        self::assertTrue($result['resolved']);
        self::assertSame('submitted', $result['before']);
        self::assertSame('confirmed', $result['after']);
        self::assertCount(1, $requests);
        self::assertSame($receipt, $this->service()->status($this->customer->id, $a['checkoutId'])['receipt']);
        $this->assertDatabaseHas('customer_payment_provider_transactions', ['refund_id' => $id, 'state' => 'matched']);
        self::assertSame('7.00', $this->service()->status($this->customer->id, $a['checkoutId'])['refundedAmount']);
    }

    public function test_http_routes_are_owner_scoped_and_fail_closed_without_domain(): void
    {
        Http::fake();
        $this->postJson('/api/v1/user/payments', [
            'section' => 'supermarket', 'quoteId' => $this->quote, 'idempotencyKey' => 'payment-key-000001',
        ])->assertStatus(503);
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $this->quote, 'idempotencyKey' => 'payment-key-000001', 'amount' => '0.00',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('customer_payment_attempts', 0);
        Http::assertNothingSent();
        $this->domain->amount = '0.00';
        $a = $this->start();
        $this->getJson('/api/v1/user/payments/'.$a['checkoutId'])->assertOk()->assertJsonPath('data.checkoutId', $a['checkoutId']);
        $this->getJson('/api/v1/user/payments/pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/user/payments/quotes/restaurant/'.$this->quote)
            ->assertOk()->assertJsonPath('data.payment.checkoutId', $a['checkoutId']);
        config(['shamcash.commerce_required' => true, 'shamcash.checkout_enabled' => false]);
        $this->getJson('/api/v1/user/payments/capabilities')->assertOk()
            ->assertJsonPath('data.restaurant.required', true)->assertJsonPath('data.restaurant.canInitiate', false);
        $this->getJson('/api/v1/user/payments/quotes/restaurant/'.$this->quote)
            ->assertOk()->assertJsonPath('data.payment.checkoutId', $a['checkoutId']);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/user/payments/quotes/restaurant/'.$this->quote)
            ->assertOk()->assertJsonPath('data.payment', null);
        $this->getJson('/api/v1/user/payments/'.$a['checkoutId'])->assertNotFound();
        $this->getJson('/api/v1/user/payments/pending')->assertOk()->assertJsonCount(0, 'data');
        Http::assertNothingSent();
    }

    public function test_bad_callback_and_unknown_bill_do_not_authorize_payment(): void
    {
        $this->postJson('/api/webhooks/shamcash', ['encData' => 'invalid'])->assertStatus(400);
        $this->assertDatabaseCount('customer_payment_events', 0);
        $token = app(ShamCashJweService::class)->encrypt([
            'billNo' => 'unknown-bill', 'statusId' => 4, 'tranId' => 12,
        ], self::KEY, now()->timestamp);
        $this->postJson('/api/webhooks/shamcash', ['encData' => $token])->assertOk();
        $this->processEvents();
        $this->assertDatabaseHas('customer_payment_events', ['state' => 'quarantined', 'exception_code' => 'UNKNOWN_BILL']);
        $this->assertDatabaseCount('customer_payment_attempts', 0);
    }

    public function test_return_page_and_disabled_checkout_cannot_create_bill(): void
    {
        config(['shamcash.checkout_enabled' => false]);
        Http::fake();
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $this->quote, 'idempotencyKey' => 'payment-key-000001',
        ])->assertStatus(503);
        $this->get('/payments/shamcash/return?paid=true&billNo=forged')->assertOk();
        $this->assertDatabaseCount('customer_payment_checkouts', 0);
        Http::assertNothingSent();
    }

    protected function beforeRefreshingDatabase(): void
    {
        if (app()->environment('testing') && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:') {
            return;
        }
        $cfg = config('database.connections.mysql');
        if (! app()->environment('testing') || getenv('SHAM_CASH_WP02_EPHEMERAL') !== '1'
            || config('database.default') !== 'mysql' || ($cfg['host'] ?? null) !== '127.0.0.1'
            || (int) ($cfg['port'] ?? 0) !== 33317 || ($cfg['database'] ?? null) !== 'shamcash_wp02_test'
            || ! empty($cfg['url'])) {
            $this->markTestSkipped('Only the disposable WP-02 test database is permitted.');
        }
        $server = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir');
        $normalize = static fn (string $path): string => mb_strtolower(mb_rtrim(str_replace('\\', '/', $path), '/'));
        if ($server->db !== 'shamcash_wp02_test' || (int) $server->port !== 33317
            || $normalize($server->datadir) !== $normalize((string) getenv('SHAM_CASH_WP02_DATADIR'))) {
            $this->markTestSkipped('WP-02 MySQL server identity mismatch.');
        }
    }

    private function refundFixture(array &$rows, array &$requests, string &$mode): array
    {
        $sent = [];
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) use (&$rows, &$requests, &$mode, &$sent) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);
            if ($mode === 'rejected' && str_ends_with($request->url(), '/refundBill')) {
                $requests[] = array_intersect_key($payload, array_flip(['billNo', 'amount', 'idempotencyKey']));

                return Http::response(['result' => 1700, 'succeeded' => false, 'data' => null]);
            }
            $data = match (true) {
                str_ends_with($request->url(), '/createBill') => [
                    'billNo' => $payload['billNo'], 'statusId' => 1, 'tranId' => null,
                    'amount' => $payload['amount'], 'currencyId' => 2, 'refunds' => [],
                    'paymentUrl' => 'https://checkout.example.test/pay',
                ],
                str_ends_with($request->url(), '/getTransactions') => [
                    'list' => $page = array_values(array_filter($rows, fn ($row) => $row['tranId'] > ($payload['afterTranId'] ?? 0))),
                    'hasMore' => false, 'lastReturnedTranId' => $mode === 'bad_page' ? 1 : ($page === [] ? 0 : end($page)['tranId']),
                ],
                str_ends_with($request->url(), '/refundBill') => (function () use ($payload, &$rows, &$requests, &$mode, &$sent) {
                    $requests[] = array_intersect_key($payload, array_flip(['billNo', 'amount', 'idempotencyKey']));
                    $key = $payload['idempotencyKey'];
                    if (! isset($sent[$key])) {
                        $sent[$key] = 9007199254740994 + count($sent);
                        $rows[] = ['tranId' => $sent[$key], 'billNo' => $payload['billNo'], 'currencyId' => 2,
                            'tranTypeId' => 2, 'amount' => $mode === 'mismatch' ? '7.01' : $payload['amount']];
                    }
                    if ($mode === 'lost') {
                        throw new \Illuminate\Http\Client\ConnectionException('Mock lost response');
                    }

                    return ['tranId' => $sent[$key]];
                })(),
                default => throw new RuntimeException('Unexpected provider operation in test.'),
            };

            return Http::response(['result' => 2500, 'succeeded' => true, 'data' => $data]);
        }]);
        $a = $this->start();
        $this->webhook($a);
        $this->processEvents();
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($a['checkoutId']);
        $rows[] = ['tranId' => 9007199254740993, 'billNo' => $this->attempt($a)->bill_no,
            'currencyId' => 2, 'tranTypeId' => 1, 'amount' => '12.30'];

        return [$a, DB::table('customer_payment_allocations')->first(), $receipt];
    }

    private function service(): CustomerPaymentService
    {
        return app(CustomerPaymentService::class);
    }

    private function start(?string $quote = null, string $key = 'payment-key-000001'): array
    {
        return $this->service()->initiate((int) $this->customer->id, 'restaurant', $quote ?? $this->quote, $key);
    }

    private function fakeBill(int $status = 1, ?int $tranId = null, string $amount = '12.30'): void
    {
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) use ($status, $tranId, $amount) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);

            return Http::response([
                'result' => 2500, 'succeeded' => true,
                'data' => [
                    'billNo' => $payload['billNo'], 'statusId' => $status, 'tranId' => $tranId,
                    'amount' => $amount, 'currencyId' => 2, 'refunds' => [],
                    'paymentUrl' => 'https://checkout.example.test/pay?token=opaque',
                ],
            ]);
        }]);
    }

    private function attempt(array $checkout): object
    {
        return DB::table('customer_payment_attempts')->where('checkout_id', $checkout['checkoutId'])->first();
    }

    private function webhook(array $checkout, int $status = 4, ?int $tran = 9007199254740993, bool $inline = true): void
    {
        $token = app(ShamCashJweService::class)->encrypt([
            'billNo' => $this->attempt($checkout)->bill_no,
            'statusId' => $status, 'tranId' => $tran,
        ], self::KEY, now()->timestamp);
        if ($inline) {
            $this->postJson('/api/webhooks/shamcash', ['encData' => $token])->assertOk();
        } else {
            // Stage a durable inbox event to exercise recovery and conflicting evidence.
            $event = \App\Services\Payments\ShamCashProviderEvent::decode(app(ShamCashJweService::class), $token, self::KEY, now()->timestamp);
            $this->service()->acceptEvent($event, \App\Services\Payments\ShamCashAccount::sandbox());
        }
    }

    private function processEvents(): void
    {
        foreach (DB::table('customer_payment_events')->orderBy('id')->pluck('id') as $id) {
            $this->service()->processEvent((int) $id);
        }
    }
}

/** Test-only domain; no real business order writer is enabled in WP-02. */
final class PaymentTestDomain implements PaymentCheckoutDomain
{
    public string $amount = '12.30';

    public int $released = 0;

    public bool $badAllocation = false;

    public function prepare(int $userId, string $quoteId, string $checkoutId): array
    {
        return [
            'subject' => 'test-cart', 'purpose' => 'initial', 'fingerprint' => hash('sha256', $quoteId),
            'amount' => $this->amount, 'currencyId' => 2, 'reservation' => ['id' => $checkoutId],
        ];
    }

    public function finalize(object $checkout): array
    {
        // A synthetic receipt marker proves rollback on both SQLite and MySQL.
        // No business order table is touched by this test adapter.
        $id = (string) DB::table('commerce_checkout_receipts')->insertGetId([
            'user_id' => $checkout->user_id,
            'section' => $checkout->section,
            'cart_id' => 1,
            'idempotency_key' => $checkout->id,
            'payload_fingerprint' => $checkout->quote_fingerprint,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'receipt' => ['orderIds' => [$id]],
            'allocations' => [['type' => 'test', 'id' => $id, 'amount' => $this->badAllocation ? '0.01' : $this->amount]],
        ];
    }

    public function release(object $checkout): void
    {
        $this->released++;
    }
}
