<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Services\Payments\ShamCashClient;
use App\Services\Payments\ShamCashJweService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class ShamCashClientTest extends TestCase
{
    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'shamcash.sandbox_enabled' => true,
            'shamcash.sandbox.base_url' => 'https://sandbox.example.test',
            'shamcash.sandbox.api_host' => 'sandbox.example.test',
            'shamcash.sandbox.payment_host' => 'checkout.example.test',
            'shamcash.sandbox.agent_key' => 'test-agent',
            'shamcash.sandbox.encryption_key' => self::KEY,
            'shamcash.sandbox.callback_url' => 'https://dllni.example.test/webhooks/shamcash',
            'shamcash.sandbox.redirect_url' => 'https://dllni.example.test/payments/return',
            'telescope.enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    public function test_all_four_requests_use_encrypted_contract_and_do_not_retry_business_errors(): void
    {
        Http::fake(['https://sandbox.example.test/*' => Http::response(['result' => 1704, 'succeeded' => false, 'data' => null])]);
        $client = app(ShamCashClient::class);
        self::assertSame(1704, $client->createBill('test-0001', '12.30', 2)->result);
        $client->getBillInfo('test-0001');
        $client->refundBill('test-0001', '1.00', 'refund-0001');
        $client->getTransactions(42, 10);
        Http::assertSentCount(4);
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/api/ElectronicPayment/createBill')) {
                return false;
            }
            self::assertSame(['agentKey', 'encData'], array_keys($request->data()));
            self::assertSame('test-agent', $request['agentKey']);
            $payload = (new ShamCashJweService)->decrypt($request['encData'], self::KEY, now()->timestamp);
            self::assertSame('test-0001', $payload['billNo']);
            self::assertSame(2, $payload['currencyId']);

            return true;
        });
    }

    public function test_disabled_sandbox_does_not_send_request(): void
    {
        config(['shamcash.sandbox_enabled' => false]);
        Http::fake();
        try {
            app(ShamCashClient::class)->getBillInfo('test-0001');
            self::fail('A disabled sandbox must not send.');
        } catch (RuntimeException $e) {
            self::assertSame('Sham Cash sandbox is unavailable.', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_transaction_pages_keep_the_same_date_range_and_advance_the_cursor(): void
    {
        $endpoint = 'https://sandbox.example.test/api/ElectronicPayment/getTransactions';
        Http::fake([$endpoint => Http::sequence()
            ->push(['result' => 2500, 'succeeded' => true, 'data' => ['hasMore' => true, 'lastReturnedTranId' => 42, 'list' => []]])
            ->push(['result' => 2500, 'succeeded' => true, 'data' => ['hasMore' => false, 'lastReturnedTranId' => 43, 'list' => []]])]);
        $client = app(ShamCashClient::class);
        $first = $client->getTransactions(0, 10, '2026-11-01', '2026-11-29');
        self::assertTrue($first->data['hasMore']);
        $second = $client->getTransactions($first->data['lastReturnedTranId'], 10, '2026-11-01', '2026-11-29');
        self::assertFalse($second->data['hasMore']);
        Http::assertSentCount(2);
        foreach (Http::recorded() as $index => [$request]) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);
            self::assertSame($endpoint, $request->url());
            self::assertSame([0, 42][$index], $payload['afterTranId']);
            self::assertSame('2026-11-01', $payload['fromDate']);
            self::assertSame('2026-11-29', $payload['toDate']);
            self::assertSame(10, $payload['limit']);
        }
    }

    public function test_invalid_reconciliation_dates_never_reach_the_provider(): void
    {
        Http::fake();
        $client = app(ShamCashClient::class);
        foreach ([['2026-02-30', null], ['2026-3-01', null], ['2026-11-29', '2026-11-01']] as [$start, $end]) {
            try {
                $client->getTransactions(fromDate: $start, toDate: $end);
                self::fail('An invalid reconciliation date must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringStartsWith('Invalid transaction date', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_transport_failure_is_unknown_and_does_not_retry(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        try {
            app(ShamCashClient::class)->getBillInfo('test-0001');
            self::fail('Transport failure must not be a confirmed result.');
        } catch (RuntimeException $e) {
            self::assertSame('Sham Cash transport outcome unknown.', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_unapproved_checkout_url_is_rejected(): void
    {
        $client = app(ShamCashClient::class);
        self::assertSame('https://checkout.example.test/pay?bill=opaque', $client->validatePaymentUrl('https://checkout.example.test/pay?bill=opaque'));
        $this->expectException(RuntimeException::class);
        $client->validatePaymentUrl('https://checkout.example.test.evil.test/pay');
    }
}
