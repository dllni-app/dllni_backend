<?php

declare(strict_types=1);

namespace App\Services\Payments;

use InvalidArgumentException;
use SensitiveParameter;

/** Authenticated notification, not by itself evidence of the immutable amount. */
final readonly class ShamCashProviderEvent
{
    private function __construct(
        public string $billNo,
        public ShamCashBillStatus $status,
        public ?string $transactionId,
    ) {}

    public static function decode(
        ShamCashJweService $jwe,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $key,
        int $now,
    ): self {
        $payload = $jwe->decrypt($token, $key, $now);
        $bill = $payload['billNo'] ?? null;
        $status = is_int($payload['statusId'] ?? null)
            ? ShamCashBillStatus::tryFrom($payload['statusId'])
            : null;
        $transaction = $payload['tranId'] ?? null;
        if (! is_string($bill) || preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $bill) !== 1
            || ! array_key_exists('tranId', $payload)
            || ! in_array($status, [ShamCashBillStatus::Paid, ShamCashBillStatus::Expired], true)) {
            throw new InvalidArgumentException('Invalid Sham Cash notification.');
        }
        if ($status === ShamCashBillStatus::Paid) {
            if ((! is_int($transaction) && ! is_string($transaction))
                || preg_match('/\A[1-9][0-9]{0,19}\z/D', (string) $transaction) !== 1) {
                throw new InvalidArgumentException('Invalid Sham Cash transaction identity.');
            }
            $transaction = (string) $transaction;
        } elseif ($transaction !== null) {
            throw new InvalidArgumentException('Invalid expired bill notification.');
        }

        return new self($bill, $status, $transaction);
    }
}
