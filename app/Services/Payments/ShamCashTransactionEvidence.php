<?php

declare(strict_types=1);

namespace App\Services\Payments;

use InvalidArgumentException;

/** Normalized money evidence. Never use a success envelope alone. */
final class ShamCashTransactionEvidence
{
    public static function transactionId(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]{0,18}\z/D', (string) $value) !== 1
            || (string) (int) $value !== (string) $value) {
            throw new InvalidArgumentException('INVALID_PROVIDER_TRANSACTION_ID');
        }

        return (int) $value;
    }

    public static function refundId(ShamCashResponse $response): int
    {
        if (! $response->successful() || ! is_array($response->data)) {
            throw new InvalidArgumentException('INVALID_REFUND_RESPONSE');
        }

        return self::transactionId($response->data['tranId'] ?? null);
    }

    /** Validate the complete page before persisting any cursor-advancing rows. */
    public static function page(ShamCashResponse $response, int $after, int $limit): array
    {
        $data = $response->data;
        if (! $response->successful() || ! is_array($data)
            || ! is_bool($data['hasMore'] ?? null)
            || ! is_array($data['list'] ?? null) || ! array_is_list($data['list'])
            || count($data['list']) > $limit) {
            throw new InvalidArgumentException('INVALID_TRANSACTION_PAGE');
        }
        $rows = [];
        $last = $after;
        foreach ($data['list'] as $row) {
            if (! is_array($row) || ! is_string($row['billNo'] ?? null)
                || preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $row['billNo']) !== 1
                || ! in_array($row['currencyId'] ?? null, [1, 2], true)
                || ! in_array($row['tranTypeId'] ?? null, [1, 2], true)
                || (! is_string($row['amount'] ?? null) && ! is_int($row['amount'] ?? null))) {
                throw new InvalidArgumentException('INVALID_TRANSACTION_ROW');
            }
            $id = self::transactionId($row['tranId'] ?? null);
            if ($id <= $last) {
                throw new InvalidArgumentException('INVALID_TRANSACTION_CURSOR');
            }
            $last = $id;
            $rows[] = ['tran_id' => $id, 'bill_no' => $row['billNo'],
                'tran_type_id' => $row['tranTypeId'], 'currency_id' => $row['currencyId'],
                'amount' => ShamCashAmount::positive((string) $row['amount'])];
        }
        $cursor = $data['lastReturnedTranId'] ?? null;
        if (($rows === [] && ($data['hasMore'] || ! in_array($cursor, [0, '0', $after, (string) $after], true)))
            || ($rows !== [] && self::transactionId($cursor) !== $last)) {
            throw new InvalidArgumentException('INVALID_TRANSACTION_CURSOR');
        }

        return $rows;
    }
}
