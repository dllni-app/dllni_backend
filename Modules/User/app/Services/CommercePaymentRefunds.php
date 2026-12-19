<?php

declare(strict_types=1);

namespace Modules\User\Services;

use App\Services\Payments\PaymentRefundService;
use App\Services\Payments\ShamCashAmount;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal only; callers own cancellation/edit authorization and the order lock. */
final class CommercePaymentRefunds
{
    public function reserveCancellation(Order $order, string $reason): void
    {
        if ($order->payment_checkout_id === null) {
            return;
        }
        // Current commerce cancellation commands do not calculate a fee.
        // Never interpret an unimplemented policy or a supplied fee as authorization.
        if (($order->cancellation_fee_amount !== null && ShamCashAmount::minorUnits((string) $order->cancellation_fee_amount) !== 0)
            || $order->cancellation_policy_id !== null || ! empty($order->cancellation_policy_snapshot)) {
            throw new ConflictHttpException('PAYMENT_CANCELLATION_REFUND_REVIEW_REQUIRED');
        }
        [$checkout, $allocation, $remaining] = $this->balance($order);
        if ($remaining !== ShamCashAmount::minorUnits((string) $order->total_amount)) {
            throw new ConflictHttpException('REFUND_BALANCE_INVALID');
        }
        if ($remaining > 0) {
            app(PaymentRefundService::class)->reserve($checkout->id, $allocation->id,
                ShamCashAmount::fromMinorUnits($remaining), 'commerce-cancel-restaurant-'.$order->id, $reason);
        }
    }

    public function reserveReduction(Order $order, int $minor, string $key): ?string
    {
        [$checkout, $allocation, $remaining] = $this->balance($order);
        if ($remaining !== ShamCashAmount::minorUnits((string) $order->total_amount) || $minor < 0 || $minor > $remaining) {
            throw new ConflictHttpException('REFUND_BALANCE_INVALID');
        }
        if ($minor === 0) {
            return null;
        }

        return app(PaymentRefundService::class)->reserve($checkout->id, $allocation->id,
            ShamCashAmount::fromMinorUnits($minor), $key, 'merchant_item_reduction');
    }

    /** A courier return can be operationally necessary without establishing refund liability. */
    public function recordDeliveryReview(Order|SmOrder $order): void
    {
        if ($order->payment_checkout_id === null) {
            return;
        }
        if (DB::transactionLevel() === 0) {
            throw new ConflictHttpException('PAYMENT_REFUND_TRANSACTION_REQUIRED');
        }
        $section = $order instanceof Order ? 'restaurant' : 'supermarket';
        $checkout = DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->lockForUpdate()->first();
        if ($checkout === null || $checkout->state !== 'completed') {
            throw new ConflictHttpException('REFUND_NOT_AVAILABLE');
        }
        if (! DB::table('customer_payment_refunds')->where('checkout_id', $checkout->id)
            ->where('intent_key', 'commerce-cancel-'.$section.'-'.$order->id)->exists()
            && ShamCashAmount::minorUnits((string) $order->total_amount) > 0
            && $checkout->exception_code === null) {
            DB::table('customer_payment_checkouts')->where('id', $checkout->id)->update([
                'exception_code' => 'DELIVERY_CANCELLATION_REFUND_REVIEW', 'updated_at' => now(),
            ]);
        }
    }

    public function assertCancellationRecorded(Order|SmOrder $order): void
    {
        if (DB::transactionLevel() === 0) {
            throw new ConflictHttpException('PAYMENT_REFUND_TRANSACTION_REQUIRED');
        }
        $section = $order instanceof Order ? 'restaurant' : 'supermarket';
        $checkout = DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->lockForUpdate()->first();
        if ($checkout !== null && $checkout->state === 'completed'
            && (ShamCashAmount::minorUnits((string) $order->total_amount) === 0
                || $checkout->exception_code === 'DELIVERY_CANCELLATION_REFUND_REVIEW'
                || DB::table('customer_payment_refunds')->where('checkout_id', $checkout->id)
                    ->where('intent_key', 'commerce-cancel-'.$section.'-'.$order->id)->exists())) {
            return;
        }
        throw new ConflictHttpException('PAYMENT_CANCELLATION_REFUND_REQUIRED');
    }

    private function balance(Order $order): array
    {
        if (DB::transactionLevel() === 0 || $order->payment_checkout_id === null) {
            throw new ConflictHttpException('PAYMENT_REFUND_TRANSACTION_REQUIRED');
        }
        $checkout = DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->lockForUpdate()->first();
        DB::table('customer_payment_attempts')->where('checkout_id', $order->payment_checkout_id)->lockForUpdate()->first();
        $allocation = DB::table('customer_payment_allocations')->where('checkout_id', $order->payment_checkout_id)
            ->where('target_type', 'restaurant_order')->where('target_id', (string) $order->id)->lockForUpdate()->first();
        $allocated = $checkout === null ? 0 : DB::table('customer_payment_allocations')
            ->where('checkout_id', $checkout->id)->pluck('amount')
            ->sum(fn ($amount): int => ShamCashAmount::minorUnits((string) $amount));
        if ($checkout === null || $checkout->state !== 'completed' || $checkout->exception_code !== null
            || $allocation === null || (int) $checkout->user_id !== (int) $order->user_id
            || ShamCashAmount::minorUnits((string) $checkout->amount) !== $allocated) {
            throw new ConflictHttpException('REFUND_NOT_AVAILABLE');
        }
        $remaining = ShamCashAmount::minorUnits((string) $allocation->amount);
        foreach (DB::table('customer_payment_refunds')->where('allocation_id', $allocation->id)->lockForUpdate()->get(['amount']) as $refund) {
            $remaining -= ShamCashAmount::minorUnits((string) $refund->amount);
        }
        if ($remaining < 0) {
            throw new ConflictHttpException('REFUND_BALANCE_INVALID');
        }

        return [$checkout, $allocation, $remaining];
    }
}
