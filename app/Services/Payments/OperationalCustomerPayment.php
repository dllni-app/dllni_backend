<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;

/**
 * Read-only operational projection of the original customer collection.
 * It is not a merchant payout, worker settlement, or collection instruction.
 * Never expose payment URLs, provider credentials or transaction evidence.
 */
final class OperationalCustomerPayment
{
    public static function isGuardedV3CashOnDelivery(?CleaningBooking $booking = null): bool
    {
        return $booking !== null
            && $booking->contract_version === 'v3'
            && $booking->payment_checkout_id === null
            && data_get($booking->property_details, 'v3_payment_method') === 'cash_on_delivery'
            && config('cleaning_v3_catalog.dual_payment_enabled', false) === true
            && config('cleaning_v3_catalog.cash_quote_enabled', false) === true
            && config('cleaning_v3_catalog.cash_settlement_enabled', false) === true;
    }

    public static function legacyCashRetired(?CleaningBooking $booking = null): bool
    {
        // Keep historic cash orders retired. Only a newly signed, server-recorded
        // V3 COD booking may participate in the separately gated cash workflow.
        if (self::isGuardedV3CashOnDelivery($booking)) {
            return false;
        }
        return (bool) config('shamcash.cleaning_required', false);
    }

    /** New legacy assignments and price changes cannot create collection obligations at cutover. */
    public static function assertLegacyCleaningMutationAllowed(CleaningBooking $booking): void
    {
        if (self::legacyCashRetired($booking) || $booking->payment_checkout_id !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'payment' => ['CUSTOMER_CASH_COLLECTION_RETIRED'],
            ]);
        }
    }

    public static function merchant(Order|SmOrder $order): array
    {
        $section = $order instanceof Order ? 'restaurant' : 'supermarket';

        return self::label(self::project($order->payment_checkout_id, $section, (int) $order->id,
            (int) ($order instanceof Order ? $order->user_id : $order->customer_id)));
    }

    public static function cleaning(CleaningBooking $booking): array
    {
        // This is booking-scoped collection, never the visit settlement state.
        // Existing domain evidence includes every applied delta and reduction.
        if ($booking->payment_checkout_id !== null) {
            return self::label(DB::transaction(function () use ($booking): array {
                $locked = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
                $rows = app(\Modules\Cleaning\Services\CleaningCustomerPayment::class)->summary($locked);
                $row = $rows[0] ?? [];

                return [
                    'method' => 'sham_cash',
                    'status' => $row['status'] ?? 'review_required',
                    'requiresCustomerCollection' => false,
                ];
            }, 3));
        }

        if (data_get($booking->property_details, 'v3_payment_method') === 'cash_on_delivery'
            && ! self::legacyCashRetired($booking)) {
            $visits = $booking->sessions()->get(['payment_status']);
            $settled = $visits->isNotEmpty() && $visits->every(fn ($visit) => $visit->payment_status === 'settled');
            return self::label([
                'method' => 'cash_on_delivery',
                'status' => $settled ? 'cash_collected' : 'due_on_delivery',
                'requiresCustomerCollection' => ! $settled,
            ]);
        }

        return self::label(self::legacy());
    }

    public static function delivery(DeliveryOrder $delivery): array
    {
        // Unsupported historical source records require review, not collection.
        if (! in_array($delivery->source_type, ['restaurant_order', 'supermarket_order'], true)) {
            return self::label(['method' => 'unknown', 'status' => 'review_required', 'requiresCustomerCollection' => false]);
        }
        $source = $delivery->source;

        return $source instanceof Order || $source instanceof SmOrder
            ? self::merchant($source)
            : self::label(['method' => 'unknown', 'status' => 'review_required', 'requiresCustomerCollection' => false]);
    }

    private static function legacy(): array
    {
        return [
            'method' => 'legacy',
            'status' => 'unknown',
            // Never instruct collection just because a legacy record lacks
            // an electronic checkout. Historic settlement is a finance task.
            'requiresCustomerCollection' => false,
        ];
    }

    private static function project(?string $checkoutId, string $section, int $orderId, int $customerId): array
    {
        if ($checkoutId === null) {
            return self::legacy();
        }
        $result = ['method' => 'sham_cash', 'status' => 'review_required', 'requiresCustomerCollection' => false];
        $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->first();
        if ($checkout === null || $checkout->section !== $section || (int) $checkout->user_id !== $customerId
            || $checkout->state !== 'completed' || $checkout->exception_code !== null || $checkout->receipt === null) {
            return $result;
        }
        $allocation = DB::table('customer_payment_allocations')->where('checkout_id', $checkoutId)
            ->where('target_type', $section.'_order')->where('target_id', (string) $orderId)
            ->where($section.'_order_id', $orderId)->first();
        if ($allocation === null || (int) $allocation->currency_id !== (int) $checkout->currency_id
            || ShamCashAmount::normalize((string) $allocation->amount) !== ShamCashAmount::normalize((string) $checkout->amount)) {
            return $result;
        }
        $amount = ShamCashAmount::minorUnits((string) $allocation->amount);
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->first();
        if ($amount === 0) {
            return $attempt === null ? array_replace($result, ['method' => 'no_charge', 'status' => 'no_charge']) : $result;
        }
        if ($attempt === null || ! $attempt->mapping_verified || $attempt->state !== 'paid'
            || $attempt->provider_tran_id === null || (int) $attempt->provider_status !== ShamCashBillStatus::Paid->value
            || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
            return $result;
        }
        $reserved = 0;
        $confirmed = 0;
        foreach (DB::table('customer_payment_refunds')->where('allocation_id', $allocation->id)->get(['state', 'amount']) as $refund) {
            $minor = ShamCashAmount::minorUnits((string) $refund->amount);
            $reserved += $minor;
            if ($refund->state === 'confirmed') {
                $confirmed += $minor;
            }
        }
        if ($reserved > $amount) {
            return $result;
        }

        return array_replace($result, ['status' => $reserved > $confirmed ? 'refund_pending'
            : ($confirmed === $amount ? 'refunded' : ($confirmed > 0 ? 'partially_refunded' : 'paid'))]);
    }

    private static function label(array $payment): array
    {
        return $payment + ['labelAr' => match ($payment['status']) {
            'paid' => 'مدفوع عبر شام كاش',
            'due_on_delivery' => 'الدفع عند التسليم — المبلغ غير محصّل',
            'cash_collected' => 'تم تحصيل الدفع عند التسليم',
            'no_charge' => 'لا مبلغ مستحق على العميل',
            'refund_pending' => 'استرداد قيد المعالجة',
            'refunded' => 'تم استرداد المبلغ',
            'partially_refunded' => 'تم استرداد جزء من المبلغ',
            'review_required' => 'حالة الدفع قيد المراجعة',
            'not_applicable' => 'لا يرتبط بدفع طلب العميل',
            default => 'حالة دفع سابقة غير مؤكدة',
        }];
    }
}
