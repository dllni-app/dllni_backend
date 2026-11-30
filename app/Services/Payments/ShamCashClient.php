<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Transport only. No order writer, automatic retry, or payment authorization.
 * An uncertain create/refund outcome must be reconciled by its original identity.
 */
final readonly class ShamCashClient
{
    public function __construct(private ShamCashJweService $jwe) {}

    public function createBill(string $billNo, string $amount, int $currencyId): ShamCashResponse
    {
        $this->validateBill($billNo);
        if (! in_array($currencyId, [1, 2], true)) {
            throw new InvalidArgumentException('Unsupported payment currency.');
        }

        return $this->send('createBill', [
            'billNo' => $billNo,
            'amount' => ShamCashAmount::positive($amount),
            'currencyId' => $currencyId,
            'callbackUrl' => $this->httpsUrl(config('shamcash.sandbox.callback_url')),
            'redirectUrl' => $this->httpsUrl(config('shamcash.sandbox.redirect_url')),
        ]);
    }

    public function getBillInfo(string $billNo): ShamCashResponse
    {
        $this->validateBill($billNo);

        return $this->send('getBillInfo', ['billNo' => $billNo]);
    }

    public function refundBill(string $billNo, string $amount, string $idempotencyKey): ShamCashResponse
    {
        $this->validateBill($billNo);
        if (mb_strlen($idempotencyKey) < 10 || mb_strlen($idempotencyKey) > 100
            || preg_match('/\A[A-Za-z0-9_-]+\z/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid refund identity.');
        }

        return $this->send('refundBill', [
            'billNo' => $billNo,
            'amount' => ShamCashAmount::positive($amount),
            'idempotencyKey' => $idempotencyKey,
        ]);
    }

    public function getTransactions(?int $afterTranId = null, int $limit = 100, ?string $fromDate = null, ?string $toDate = null): ShamCashResponse
    {
        if ($limit < 10 || $limit > 2500 || ($afterTranId !== null && $afterTranId < 0)) {
            throw new InvalidArgumentException('Invalid transaction pagination.');
        }
        foreach ([$fromDate, $toDate] as $date) {
            if ($date !== null && (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $date, $parts) !== 1
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                throw new InvalidArgumentException('Invalid transaction date.');
            }
        }
        if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
            throw new InvalidArgumentException('Invalid transaction date range.');
        }
        $payload = ['limit' => $limit];
        if ($afterTranId !== null) {
            $payload['afterTranId'] = $afterTranId;
        }
        if ($fromDate !== null) {
            $payload['fromDate'] = $fromDate;
        }
        if ($toDate !== null) {
            $payload['toDate'] = $toDate;
        }

        return $this->send('getTransactions', $payload);
    }

    public function validatePaymentUrl(mixed $url): string
    {
        return $this->httpsUrl($url, config('shamcash.sandbox.payment_host'), true);
    }

    private function send(string $method, array $payload): ShamCashResponse
    {
        // This phase deliberately does not support live billing. Local Telescope
        // records outbound requests and responses; refuse to send while enabled.
        if (! app()->environment('local', 'testing', 'staging')
            || config('shamcash.sandbox_enabled') !== true || config('telescope.enabled') === true) {
            throw new RuntimeException('Sham Cash sandbox is unavailable.');
        }

        $base = $this->httpsUrl(config('shamcash.sandbox.base_url'), config('shamcash.sandbox.api_host'), true);
        if (parse_url($base, PHP_URL_QUERY) !== null) {
            throw new RuntimeException('Invalid Sham Cash API configuration.');
        }
        $agent = config('shamcash.sandbox.agent_key');
        $key = config('shamcash.sandbox.encryption_key');
        if (! is_string($agent) || mb_trim($agent) === '' || ! is_string($key)) {
            throw new RuntimeException('Missing Sham Cash sandbox credentials.');
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->connectTimeout(3)
                ->timeout(8)
                ->withoutRedirecting()
                ->post(mb_rtrim($base, '/').'/api/ElectronicPayment/'.$method, [
                    'agentKey' => $agent,
                    'encData' => $this->jwe->encrypt($payload, $key, now()->timestamp),
                ]);
        } catch (ConnectionException) {
            // Do not retain the original exception: it may contain request data.
            throw new RuntimeException('Sham Cash transport outcome unknown.');
        }
        if (! $response->successful() || mb_strlen($response->body(), '8bit') > 4194304) {
            throw new RuntimeException('Sham Cash transport outcome unknown.');
        }

        return ShamCashResponse::fromJson($response->body());
    }

    private function validateBill(string $billNo): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $billNo) !== 1) {
            throw new InvalidArgumentException('Invalid bill identity.');
        }
    }

    private function httpsUrl(mixed $url, mixed $host = null, bool $requireHost = false): string
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw new RuntimeException('Invalid Sham Cash HTTPS URL.');
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || ($requireHost && (! is_string($host) || $host === ''))
            || ($host !== null && (! is_string($host) || strcasecmp($parts['host'], $host) !== 0))) {
            throw new RuntimeException('Invalid Sham Cash HTTPS URL.');
        }

        return $url;
    }
}
