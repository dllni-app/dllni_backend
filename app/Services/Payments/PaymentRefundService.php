<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Internal reservation only. Domain policies authorize the amount within
 * their transaction; the durable executor sends it after commit.
 */
final class PaymentRefundService
{
    public function reserve(string $checkoutId, string $allocationId, string $amount, string $intentKey, string $reason): string
    {
        $amount = ShamCashAmount::positive($amount);
        if (preg_match('/\A[A-Za-z0-9_-]{16,80}\z/D', $intentKey) !== 1 || $reason === '' || mb_strlen($reason) > 80) {
            throw new InvalidArgumentException('INVALID_REFUND_INTENT');
        }

        return DB::transaction(function () use ($checkoutId, $allocationId, $amount, $intentKey, $reason): string {
            $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->lockForUpdate()->first();
            $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->lockForUpdate()->first();
            $allocation = DB::table('customer_payment_allocations')->where('id', $allocationId)
                ->where('checkout_id', $checkoutId)->lockForUpdate()->first();
            $eligible = $checkout !== null && ($checkout->state === 'completed'
                || ($checkout->state === 'unfulfilled_refund_pending'
                    && $allocation?->target_type === 'unfulfilled_checkout'
                    && $allocation->target_id === $checkoutId && $reason === 'paid_checkout_unfulfilled'));
            if (! $eligible || $checkout->exception_code !== null
                || $attempt === null || $attempt->state !== 'paid' || ! $attempt->mapping_verified
                || $attempt->provider_tran_id === null || (int) $attempt->provider_status !== ShamCashBillStatus::Paid->value || $allocation === null
                || (int) $allocation->currency_id !== (int) $checkout->currency_id
                || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                    ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
                throw new ConflictHttpException('REFUND_NOT_AVAILABLE');
            }
            $existing = DB::table('customer_payment_refunds')->where('checkout_id', $checkoutId)
                ->where('intent_key', $intentKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->allocation_id !== $allocationId || $existing->reason !== $reason
                    || ShamCashAmount::minorUnits((string) $existing->amount) !== ShamCashAmount::minorUnits($amount)) {
                    throw new ConflictHttpException('REFUND_IDEMPOTENCY_CONFLICT');
                }

                return $existing->id;
            }
            // Every persisted intent consumes the ceiling until explicitly
            // resolved by reconciliation. Unknown/failed is not a free balance.
            $billRemaining = ShamCashAmount::minorUnits((string) $checkout->amount);
            $allocationRemaining = ShamCashAmount::minorUnits((string) $allocation->amount);
            foreach (DB::table('customer_payment_refunds')->where('checkout_id', $checkoutId)->lockForUpdate()->get() as $refund) {
                $used = ShamCashAmount::minorUnits((string) $refund->amount);
                if ($used > $billRemaining || ($refund->allocation_id === $allocationId && $used > $allocationRemaining)) {
                    throw new ConflictHttpException('REFUND_BALANCE_INVALID');
                }
                $billRemaining -= $used;
                if ($refund->allocation_id === $allocationId) {
                    $allocationRemaining -= $used;
                }
            }
            $minor = ShamCashAmount::minorUnits($amount);
            if ($minor > $billRemaining || $minor > $allocationRemaining) {
                throw new ConflictHttpException('REFUND_LIMIT_EXCEEDED');
            }
            $id = (string) Str::uuid();
            DB::table('customer_payment_refunds')->insert([
                'id' => $id, 'checkout_id' => $checkoutId, 'allocation_id' => $allocationId,
                'intent_key' => $intentKey, 'provider_idempotency_key' => 'refund-'.$id,
                'provider_account' => $attempt->provider_account,
                'amount' => $amount, 'currency_id' => $checkout->currency_id, 'reason' => $reason,
                'state' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }, 3);
    }
}
