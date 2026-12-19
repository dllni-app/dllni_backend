<?php

declare(strict_types=1);

namespace Modules\User\Services;

use App\Services\Payments\ShamCashAmount;
use App\Services\Payments\ShamCashBillStatus;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Scoped server-only grant. No HTTP parameter, cart quote or actor role can
 * authorize a paid order. The grant is checked at the actual model writer.
 */
final class CommercePaymentAdmission
{
    private ?object $checkout = null;

    private bool $created = false;

    private ?array $reduction = null;

    public static function required(): bool
    {
        return config('shamcash.commerce_required') === true;
    }

    public function execute(string $checkoutId, Closure $writer): Order|SmOrder
    {
        if (DB::transactionLevel() === 0 || $this->checkout !== null) {
            throw new ConflictHttpException('PAYMENT_FINALIZATION_REQUIRED');
        }
        $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->lockForUpdate()->first();
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->lockForUpdate()->first();
        if ($checkout === null || ! in_array($checkout->section, ['restaurant', 'supermarket'], true)
            || $checkout->exception_code !== null || $checkout->receipt !== null || $checkout->purpose !== 'initial') {
            throw new ConflictHttpException('PAYMENT_FINALIZATION_REQUIRED');
        }
        $zero = ShamCashAmount::minorUnits((string) $checkout->amount) === 0;
        $reservation = json_decode($checkout->reservation_reference, true, 32, JSON_THROW_ON_ERROR);
        if (($zero && ($checkout->state !== 'no_charge_pending_finalization' || $attempt !== null
                || ($reservation['noChargeAuthorized'] ?? false) !== true))
            || (! $zero && ($checkout->state !== 'paid_pending_finalization' || $attempt === null
                || ! $attempt->mapping_verified || $attempt->state !== 'paid'
                || $attempt->provider_tran_id === null || (int) $attempt->provider_status !== ShamCashBillStatus::Paid->value
                || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                    ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()))) {
            throw new ConflictHttpException('PAYMENT_FINALIZATION_REQUIRED');
        }

        $this->checkout = $checkout;
        $this->created = false;
        DB::table('customer_payment_checkouts')->where('id', $checkoutId)->update(['commerce_write_phase' => 'finalizing']);
        try {
            $order = $writer();
            if (! $this->created || $order->payment_checkout_id !== $checkoutId) {
                throw new ConflictHttpException('PAYMENT_ORDER_IDENTITY_MISMATCH');
            }

            return $order;
        } finally {
            DB::table('customer_payment_checkouts')->where('id', $checkoutId)->update(['commerce_write_phase' => null]);
            $this->checkout = null;
            $this->created = false;
        }
    }

    public function allowsQuote(int $userId, string $section, int $cartId, ?string $quoteId): bool
    {
        return $this->checkout !== null && (int) $this->checkout->user_id === $userId
            && $this->checkout->section === $section && $this->checkout->subject === 'cart:'.$cartId
            && $this->checkout->quote_id === $quoteId;
    }

    public function finalizingSection(string $section): bool
    {
        return $this->checkout !== null && $this->checkout->section === $section;
    }

    public function assertPlacement(int $userId, string $section, int $cartId, ?string $quoteId): void
    {
        $groupCart = $section === 'restaurant' && Schema::hasColumn('carts', 'group_checkout_scope')
            && DB::table('carts')->where('id', $cartId)->where('group_checkout_scope', '>', 0)->exists();
        if (($this->checkout !== null || self::required() || $groupCart) && ! $this->allowsQuote($userId, $section, $cartId, $quoteId)) {
            throw new ConflictHttpException('PAYMENT_REQUIRED');
        }
    }

    public function assertCartMutable(string $section, int $cartId): void
    {
        $table = $section === 'restaurant' ? 'carts' : 'sm_carts';
        if (! Schema::hasColumn($table, 'payment_hold_checkout_id')) {
            return;
        }
        $row = DB::table($table)->where('id', $cartId)->lockForUpdate()->first();
        $hold = $row?->payment_hold_checkout_id;
        if ($section === 'restaurant' && (int) ($row?->group_checkout_scope ?? 0) > 0
            && ($hold === null || $this->checkout === null || $this->checkout->id !== $hold)) {
            throw new ConflictHttpException('PAYMENT_GROUP_CART_LOCKED');
        }
        if ($hold !== null && ($this->checkout === null || $this->checkout->id !== $hold
            || $this->checkout->section !== $section || $this->checkout->subject !== 'cart:'.$cartId)) {
            throw new ConflictHttpException('PAYMENT_CART_LOCKED');
        }
    }

    public function assertCreation(Order|SmOrder $order): void
    {
        if ($this->checkout === null) {
            if (\Database\Seeders\Support\CommerceDemoOrder::permitsCreation($order)) {
                return;
            }
            if (self::required() || $order->payment_checkout_id !== null) {
                throw new ConflictHttpException('PAYMENT_REQUIRED');
            }

            return;
        }
        $section = $order instanceof Order ? 'restaurant' : 'supermarket';
        $owner = $order instanceof Order ? $order->user_id : $order->customer_id;
        if ($this->created || $section !== $this->checkout->section || (int) $owner !== (int) $this->checkout->user_id
            || $order->payment_checkout_id !== null
            || ShamCashAmount::minorUnits((string) $order->total_amount) !== ShamCashAmount::minorUnits(app(\App\Services\Fines\CustomerFineService::class)->orderAmount($this->checkout))) {
            throw new ConflictHttpException('PAYMENT_ORDER_IDENTITY_MISMATCH');
        }
        $order->forceFill(['payment_checkout_id' => $this->checkout->id]);
        $this->created = true;
    }

    public function assertOrderItemsMutable(string $section, int $orderId): void
    {
        $table = $section === 'restaurant' ? 'orders' : 'sm_orders';
        if (! Schema::hasColumn($table, 'payment_checkout_id')) {
            return;
        }
        $checkoutId = DB::table($table)->where('id', $orderId)->lockForUpdate()->value('payment_checkout_id');
        if ($section === 'restaurant' && $this->reduction !== null
            && $this->reduction['orderId'] === $orderId && $this->reduction['checkoutId'] === $checkoutId) {
            return;
        }
        if ($checkoutId !== null && ($this->checkout === null || $this->checkout->id !== $checkoutId
            || $this->checkout->section !== $section)) {
            throw new ConflictHttpException('PAYMENT_ORDER_AMOUNT_IMMUTABLE');
        }
    }

    public function executeReduction(Order $order, ?string $refundId, array $amounts, Closure $writer): Order
    {
        if (DB::transactionLevel() === 0 || $this->checkout !== null || $this->reduction !== null
            || $order->payment_checkout_id === null) {
            throw new ConflictHttpException('PAYMENT_REDUCTION_REQUIRED');
        }
        $refund = $refundId === null ? null : DB::table('customer_payment_refunds')->where('id', $refundId)->where('checkout_id', $order->payment_checkout_id)
            ->where('state', 'reserved')->where('reason', 'merchant_item_reduction')->lockForUpdate()->first();
        $delta = ShamCashAmount::minorUnits((string) $order->total_amount) - ShamCashAmount::minorUnits($amounts['total_amount']);
        if ($delta < 0 || ($delta === 0 ? $refundId !== null
            : ($refund === null || $delta !== ShamCashAmount::minorUnits((string) $refund->amount)))) {
            throw new ConflictHttpException('PAYMENT_REDUCTION_REQUIRED');
        }
        $this->reduction = [
            'orderId' => (int) $order->id, 'checkoutId' => $order->payment_checkout_id,
            'amounts' => $amounts,
        ];
        DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->update(['commerce_write_phase' => 'reducing']);
        try {
            $result = $writer();
            foreach ($amounts as $field => $expected) {
                if ((string) $result->{$field} !== $expected) {
                    throw new ConflictHttpException('PAYMENT_REDUCTION_MISMATCH');
                }
            }

            return $result;
        } finally {
            DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->update(['commerce_write_phase' => null]);
            $this->reduction = null;
        }
    }

    public function assertUpdate(Order|SmOrder $order): void
    {
        if ($order->isDirty('payment_checkout_id')) {
            throw new ConflictHttpException('PAYMENT_ORDER_IDENTITY_IMMUTABLE');
        }
        if ($order->getOriginal('payment_checkout_id') === null) {
            return;
        }
        if ($order->isDirty('status') && ($order->status?->value ?? (string) $order->status) === 'cancelled') {
            app(CommercePaymentRefunds::class)->assertCancellationRecorded($order);
        }
        // A reduction requires an authorized refund intent; never reprice an
        // electronic order by using an old merchant edit endpoint.
        $fields = ['user_id', 'customer_id', 'restaurant_id', 'store_id', 'subtotal', 'discount_amount', 'service_fee',
            'tax_amount', 'delivery_fee', 'total_amount', 'promotion_discount_amount', 'original_items_subtotal',
            'cancellation_policy_id', 'cancellation_fee_amount', 'cancellation_policy_snapshot'];
        if ($order instanceof Order && $this->reduction !== null
            && (int) $order->id === $this->reduction['orderId'] && $order->payment_checkout_id === $this->reduction['checkoutId']) {
            foreach ($this->reduction['amounts'] as $field => $expected) {
                if ((string) $order->{$field} !== $expected) {
                    throw new ConflictHttpException('PAYMENT_REDUCTION_MISMATCH');
                }
            }
            $fields = array_values(array_diff($fields, array_keys($this->reduction['amounts'])));
        }
        if ($order->isDirty($fields)) {
            throw new ConflictHttpException('PAYMENT_ORDER_AMOUNT_IMMUTABLE');
        }
    }

    public function assertDelete(Order|SmOrder $order): void
    {
        if ($order->payment_checkout_id !== null) {
            throw new ConflictHttpException('PAYMENT_ORDER_HISTORY_IMMUTABLE');
        }
    }
}
