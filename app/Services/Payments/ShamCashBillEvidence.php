<?php

declare(strict_types=1);

namespace App\Services\Payments;

use InvalidArgumentException;

/** Strict operation-specific response mapping, never trust success alone. */
final readonly class ShamCashBillEvidence
{
    private function __construct(
        public ShamCashBillStatus $status,
        public ?string $transactionId,
        public ?string $paymentUrl,
    ) {}

    public static function fromResponse(ShamCashResponse $response, object $attempt, object $checkout, ShamCashClient $client, bool $creation): self
    {
        $data = $response->data;
        if (! $response->successful() || ! is_array($data)
            || ($data['billNo'] ?? null) !== $attempt->bill_no
            || ($data['currencyId'] ?? null) !== (int) $checkout->currency_id
            || (! is_string($data['amount'] ?? null) && ! is_int($data['amount'] ?? null))
            || ShamCashAmount::minorUnits((string) $data['amount']) !== ShamCashAmount::minorUnits((string) $checkout->amount)
            || ! is_int($data['statusId'] ?? null) || ! array_key_exists('tranId', $data)) {
            throw new InvalidArgumentException('BILL_MAPPING_MISMATCH');
        }
        $status = ShamCashBillStatus::tryFrom($data['statusId']);
        $tranId = $data['tranId'];
        if ($status === null
            || ($creation && $status !== ShamCashBillStatus::Pending)
            || ! is_array($data['refunds'] ?? null)
            || (in_array($status, [ShamCashBillStatus::Pending, ShamCashBillStatus::Paid, ShamCashBillStatus::Expired], true) && $data['refunds'] !== [])) {
            throw new InvalidArgumentException('BILL_STATUS_MISMATCH');
        }
        if (in_array($status, [ShamCashBillStatus::Pending, ShamCashBillStatus::Expired], true)) {
            if ($tranId !== null) {
                throw new InvalidArgumentException('BILL_TRANSACTION_MISMATCH');
            }
        } elseif ((! is_int($tranId) && ! is_string($tranId))
            || preg_match('/\A[1-9][0-9]{0,19}\z/D', (string) $tranId) !== 1) {
            throw new InvalidArgumentException('BILL_TRANSACTION_MISMATCH');
        }
        $url = $status === ShamCashBillStatus::Pending
            ? $client->validatePaymentUrl($data['paymentUrl'] ?? null)
            : null;

        return new self($status, $tranId === null ? null : (string) $tranId, $url);
    }
}
