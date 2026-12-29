<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\PaymentCheckoutDomain;
use App\Services\Payments\ShamCashJweService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CustomerPaymentCancelUnpaidTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private User $customer;

    private CancelTestDomain $domain;

    private string $quote;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'shamcash.checkout_enabled' => true,
            'shamcash.sandbox_enabled' => true,
            'shamcash.commerce_required' => false,
            'shamcash.sandbox.base_url' => 'https://sandbox.example.test',
            'shamcash.sandbox.api_host' => 'sandbox.example.test',
            'shamcash.sandbox.payment_host' => 'checkout.example.test',
            'shamcash.sandbox.agent_key' => 'test-agent',
            'shamcash.sandbox.encryption_key' => self::KEY,
            'shamcash.sandbox.callback_url' => 'https://dllni.example.test/api/webhooks/shamcash',
            'shamcash.sandbox.redirect_url' => 'https://dllni.example.test/payments/shamcash/return',
            'telescope.enabled' => false,
        ]);
        Http::preventStrayRequests();
        $this->freezeTime();
        $this->customer = User::factory()->create();
        $this->quote = (string) Str::uuid();
        $this->domain = new CancelTestDomain;
        app()->instance('customer-payment.domain.restaurant', $this->domain);
        Sanctum::actingAs($this->customer);
    }

    public function test_customer_can_cancel_unpaid_shamcash_checkout_before_confirmation(): void
    {
        $this->fakeProvider(createStatus: 1, infoStatus: 1);

        $checkout = app(CustomerPaymentService::class)->initiate(
            (int) $this->customer->id,
            'restaurant',
            $this->quote,
            'payment-cancel-0001',
        );

        self::assertSame('awaiting_payment', $checkout['state']);
        self::assertSame(0, $this->domain->released);

        $response = $this->postJson('/api/v1/user/payments/'.$checkout['checkoutId'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.state', 'cancelled_unpaid')
            ->assertJsonPath('data.paymentUrl', null);

        self::assertSame(1, $this->domain->released);
        self::assertSame('cancelled', DB::table('customer_payment_attempts')->where('checkout_id', $checkout['checkoutId'])->value('state'));
        self::assertNull(DB::table('customer_payment_checkouts')->where('id', $checkout['checkoutId'])->value('active_subject'));

        // Must no longer block pending list
        $this->getJson('/api/v1/user/payments/pending')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Idempotent retry returns cancelled_unpaid without releasing twice
        $this->postJson('/api/v1/user/payments/'.$checkout['checkoutId'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.state', 'cancelled_unpaid');
        self::assertSame(1, $this->domain->released);
        self::assertSame($checkout['checkoutId'], $response->json('data.checkoutId'));
    }

    public function test_customer_cannot_cancel_after_shamcash_payment_is_confirmed(): void
    {
        $this->fakeProvider(createStatus: 1, infoStatus: 4, infoTranId: 9007199254741001);

        $checkout = app(CustomerPaymentService::class)->initiate(
            (int) $this->customer->id,
            'restaurant',
            $this->quote,
            'payment-cancel-0002',
        );

        // Provider reports Paid on getBillInfo -> cancel MUST be rejected with 409 and finalize payment instead
        $this->postJson('/api/v1/user/payments/'.$checkout['checkoutId'].'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_ALREADY_CONFIRMED');

        self::assertSame(0, $this->domain->released);
        self::assertContains(
            DB::table('customer_payment_checkouts')->where('id', $checkout['checkoutId'])->value('state'),
            ['paid_pending_finalization', 'completed'],
        );

        // Subsequent cancel attempt after confirmation is also rejected with 409
        $this->postJson('/api/v1/user/payments/'.$checkout['checkoutId'].'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_ALREADY_CONFIRMED');
        self::assertSame(0, $this->domain->released);
    }

    public function test_late_paid_webhook_after_pre_confirmation_cancel_flags_reconciliation(): void
    {
        $this->fakeProvider(createStatus: 1, infoStatus: 1);

        $checkout = app(CustomerPaymentService::class)->initiate(
            (int) $this->customer->id,
            'restaurant',
            $this->quote,
            'payment-cancel-0003',
        );

        $this->postJson('/api/v1/user/payments/'.$checkout['checkoutId'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.state', 'cancelled_unpaid');

        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkout['checkoutId'])->first();
        $token = app(ShamCashJweService::class)->encrypt([
            'billNo' => $attempt->bill_no,
            'statusId' => 4,
            'tranId' => 9007199254741009,
        ], self::KEY, now()->timestamp);

        $this->postJson('/api/webhooks/shamcash', ['encData' => $token])->assertOk();

        $row = DB::table('customer_payment_checkouts')->where('id', $checkout['checkoutId'])->first();
        self::assertSame('requires_reconciliation', $row->state);
        self::assertSame('CONTRADICTORY_PAYMENT_EVIDENCE', $row->exception_code);
    }

    private function fakeProvider(int $createStatus, int $infoStatus, ?int $infoTranId = null): void
    {
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) use ($createStatus, $infoStatus, $infoTranId) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);
            $isInfo = str_ends_with($request->url(), '/getBillInfo');

            return Http::response([
                'result' => 2500,
                'succeeded' => true,
                'data' => [
                    'billNo' => $payload['billNo'],
                    'statusId' => $isInfo ? $infoStatus : $createStatus,
                    'tranId' => $isInfo ? $infoTranId : null,
                    'amount' => '12.30',
                    'currencyId' => 2,
                    'refunds' => [],
                    'paymentUrl' => 'https://checkout.example.test/pay?token=opaque',
                ],
            ]);
        }]);
    }
}

final class CancelTestDomain implements PaymentCheckoutDomain
{
    public int $released = 0;

    public function prepare(int $userId, string $quoteId, string $checkoutId): array
    {
        return [
            'subject' => 'cleaning-cancel-test',
            'purpose' => 'initial',
            'fingerprint' => hash('sha256', $quoteId),
            'amount' => '12.30',
            'currencyId' => 2,
            'reservation' => ['id' => $checkoutId],
        ];
    }

    public function finalize(object $checkout): array
    {
        return [
            'receipt' => ['orderId' => 99, 'orderNumber' => 'ORD-000099'],
            'allocations' => [['type' => 'restaurant_order', 'id' => '99', 'amount' => '12.30']],
        ];
    }

    public function release(object $checkout): void
    {
        $this->released++;
    }
}
