<?php

declare(strict_types=1);

namespace Modules\User\Services;

use App\Services\Coupons\CommercePaymentCouponHolds;
use App\Services\Payments\PaymentCheckoutDomain;
use App\Services\Payments\ShamCashAmount;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Enums\RestaurantGroupOrderStatus;
use Modules\Resturants\Models\Cart;
use Modules\Resturants\Models\RestaurantGroupOrder;
use Modules\Resturants\Services\RestaurantInventoryConsumptionService;
use Modules\Supermarket\Models\SmCart;
use Modules\Supermarket\Services\SmInventoryService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Reuse the existing commerce quote, pricing, receipt and writer pipeline. */
final readonly class CommercePaymentDomain implements PaymentCheckoutDomain
{
    public function __construct(
        private string $section,
        private CommerceCheckoutQuoteService $quotes,
        private UserRestaurantCheckoutPipelineService $restaurants,
        private UserSupermarketCheckoutPipelineService $supermarkets,
        private SmInventoryService $inventory,
        private RestaurantInventoryConsumptionService $restaurantInventory,
        private CommercePaymentCouponHolds $couponHolds,
        private CommercePaymentAdmission $admission,
    ) {}

    public function prepare(int $userId, string $quoteId, string $checkoutId): array
    {
        // Deliberate staged integration: never collect while unpaid writers
        // remain open. No production capability has been enabled.
        if (! CommercePaymentAdmission::required()) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }
        $quote = $this->quote($userId, $quoteId);
        $group = $this->lockGroup($quote);
        $selection = $this->selection($quote);
        $this->quotes->assertCurrent($userId, $this->section, (int) $quote->cart_id, $quoteId, $selection);
        $pipeline = $this->section === 'restaurant' ? $this->restaurants : $this->supermarkets;
        $preview = $pipeline->preview($userId, (int) $quote->cart_id, ...$selection);
        $amounts = json_decode($quote->amounts, true, 32, JSON_THROW_ON_ERROR);
        $this->assertAmounts($amounts, $preview['amounts']);
        $cart = $this->section === 'restaurant'
            ? Cart::query()->whereKey($quote->cart_id)->with('items.product')->lockForUpdate()->firstOrFail()
            : SmCart::query()->whereKey($quote->cart_id)->with('items.product')->lockForUpdate()->firstOrFail();
        if ($cart->payment_hold_checkout_id !== null) {
            throw new ConflictHttpException('PAYMENT_CART_LOCKED');
        }
        $merchantId = (int) ($this->section === 'restaurant' ? $cart->restaurant_id : $cart->store_id);
        $coupon = null;
        if (is_string($selection['couponCode']) && mb_trim($selection['couponCode']) !== '') {
            $coupon = $this->couponHolds->reserve($quote, $checkoutId, $merchantId, $selection['couponCode'],
                (float) $amounts['subtotal'], $this->decimal($amounts['discount']),
                function () use ($pipeline, $userId, $quote, $selection, $amounts): void {
                    $preview = $pipeline->preview($userId, (int) $quote->cart_id, ...$selection);
                    $this->assertAmounts($amounts, $preview['amounts']);
                });
        }
        $total = $this->decimal($amounts['total']);
        // A merchant-owned zero price or fully merchant-funded discount is
        // distinct from a platform-funded free order, which needs real funding.
        $noCharge = $total === '0.00' && ($coupon === null || $coupon['merchantFunded']);
        if ($total === '0.00' && ! $noCharge) {
            throw new ConflictHttpException('PAYMENT_NO_CHARGE_FUNDING_UNVERIFIED');
        }
        $stock = [];
        $ingredients = [];
        if ($this->section === 'restaurant') {
            $ingredients = $this->restaurantInventory->holdForPayment((int) $cart->restaurant_id, $cart->items);
        } else {
            $stock = $this->inventory->holdForPayment($checkoutId, $cart->items->groupBy('product_id')
                ->map(fn ($items): int => (int) $items->sum('quantity'))->all());
        }
        DB::table($cart->getTable())->where('id', $cart->id)->update(['payment_hold_checkout_id' => $checkoutId]);

        return [
            'subject' => 'cart:'.$quote->cart_id,
            'purpose' => 'initial',
            'fingerprint' => $this->fingerprint($quote),
            'amount' => $total,
            'currencyId' => 2, // existing commerce quotes are denominated in SYP; sandbox only.
            'reservation' => ['cartId' => (int) $quote->cart_id, 'stock' => $stock,
                'ingredients' => $ingredients, 'merchantId' => $merchantId, 'coupon' => $coupon,
                'groupOrderId' => $group?->id,
                'noChargeAuthorized' => $noCharge,
                'addressFingerprint' => hash('sha256', json_encode($preview['fulfillment']['address'] ?? null, JSON_THROW_ON_ERROR))],
        ];
    }

    public function finalize(object $checkout): array
    {
        $quote = $this->quote((int) $checkout->user_id, $checkout->quote_id);
        $group = $this->lockGroup($quote);
        if (! hash_equals($checkout->quote_fingerprint, $this->fingerprint($quote))) {
            throw new ConflictHttpException('QUOTE_CHANGED');
        }
        $selection = $this->selection($quote);
        $reservation = json_decode($checkout->reservation_reference, true, 32, JSON_THROW_ON_ERROR);
        if ($reservation['cartId'] !== (int) $quote->cart_id || $checkout->section !== $this->section
            || ($reservation['groupOrderId'] ?? null) !== $group?->id) {
            throw new ConflictHttpException('PAYMENT_ORDER_IDENTITY_MISMATCH');
        }
        $pipeline = $this->section === 'restaurant' ? $this->restaurants : $this->supermarkets;
        $order = $this->admission->execute($checkout->id, function () use ($checkout, $quote, $selection, $reservation, $pipeline, $group) {
            $table = $this->section === 'restaurant' ? 'carts' : 'sm_carts';
            $cart = DB::table($table)->where('id', $quote->cart_id)->lockForUpdate()->first();
            if ($cart === null || $cart->payment_hold_checkout_id !== $checkout->id) {
                throw new ConflictHttpException('PAYMENT_CART_HOLD_MISSING');
            }
            $this->detachProtectedCart($checkout, (int) $cart->id);
            app(CommercePaymentResourceProtection::class)->detachCartLines($checkout->id);
            $coupon = $reservation['coupon'] === null ? null : $this->couponHolds->release(
                $quote, $checkout->id, $reservation['coupon'], true,
            );
            // Transfer the held stock back into available stock under the same
            // product locks, then the existing placement writer reserves it.
            // Any failure rolls back both steps, retaining the original hold.
            if ($this->section === 'supermarket') {
                $this->inventory->releasePaymentHold($checkout->id, $reservation['stock']);
            }
            $preview = $pipeline->preview((int) $checkout->user_id, (int) $quote->cart_id, ...$selection);
            if (! hash_equals($reservation['addressFingerprint'], hash('sha256', json_encode($preview['fulfillment']['address'] ?? null, JSON_THROW_ON_ERROR)))) {
                throw new ConflictHttpException('QUOTE_CHANGED');
            }
            $this->assertAmounts(json_decode($quote->amounts, true, 32, JSON_THROW_ON_ERROR), $preview['amounts']);
            $order = $pipeline->place((int) $checkout->user_id, (int) $quote->cart_id, ...[
                ...$selection, 'idempotencyKey' => $checkout->idempotency_key, 'quoteId' => $quote->id,
            ]);
            if ($this->section === 'restaurant') {
                $this->restaurantInventory->transferPaymentHold($order, $reservation['ingredients']);
            }
            if ($coupon !== null) {
                $this->couponHolds->assertAndRecordPlacement($order, $reservation['coupon'], $coupon);
            }
            if ($reservation['noChargeAuthorized'] && (float) $order->platform_coupon_cost > 0.0) {
                throw new ConflictHttpException('PAYMENT_NO_CHARGE_FUNDING_UNVERIFIED');
            }
            if ($group !== null) {
                $group->update([
                    'status' => RestaurantGroupOrderStatus::Placed,
                    'placed_order_id' => $order->id,
                    'placed_at' => now(),
                ]);
            }
            app(CommercePaymentResourceProtection::class)->protectOrder($order);

            return $order;
        });

        return [
            'receipt' => ['section' => $this->section, 'orderId' => (int) $order->id, 'orderNumber' => $order->order_number]
                + ($group === null ? [] : ['groupOrderId' => $group->id]),
            'allocations' => [['type' => $this->section.'_order', 'id' => (string) $order->id, 'amount' => (string) $order->total_amount]],
        ];
    }

    public function release(object $checkout): void
    {
        $quote = $this->quote((int) $checkout->user_id, $checkout->quote_id);
        $this->lockGroup($quote);
        $reservation = json_decode($checkout->reservation_reference, true, 32, JSON_THROW_ON_ERROR);
        $table = $this->section === 'restaurant' ? 'carts' : 'sm_carts';
        $cart = DB::table($table)->where('id', $reservation['cartId'])->lockForUpdate()->first();
        if ($cart === null || $cart->payment_hold_checkout_id !== $checkout->id) {
            throw new ConflictHttpException('PAYMENT_CART_HOLD_MISSING');
        }
        $this->detachProtectedCart($checkout, (int) $cart->id);
        if ($reservation['coupon'] !== null) {
            $this->couponHolds->release($quote, $checkout->id, $reservation['coupon'], false);
        }
        if ($this->section === 'supermarket') {
            $this->inventory->releasePaymentHold($checkout->id, $reservation['stock']);
        } else {
            $this->restaurantInventory->releasePaymentHold($reservation['merchantId'], $reservation['ingredients']);
        }
        DB::table($table)->where('id', $cart->id)->update(['payment_hold_checkout_id' => null]);
        DB::table('customer_payment_checkouts')->where('id', $checkout->id)->update([
            $this->section === 'restaurant' ? 'protected_restaurant_id' : 'protected_supermarket_store_id' => null,
        ]);
        app(CommercePaymentResourceProtection::class)->release($checkout->id);
    }

    /** The checkout and cart are already locked; rollback restores this FK on failure. */
    private function detachProtectedCart(object $checkout, int $cartId): void
    {
        $column = 'held_'.$this->section.'_cart_id';
        if ((int) $checkout->{$column} !== $cartId) {
            throw new ConflictHttpException('PAYMENT_CART_HOLD_MISSING');
        }
        DB::table('customer_payment_checkouts')->where('id', $checkout->id)->update([$column => null]);
    }

    /** Group lock precedes cart locks, as in organizer review and cancellation. */
    private function lockGroup(object $quote): ?RestaurantGroupOrder
    {
        if ($this->section !== 'restaurant') {
            return null;
        }
        $scope = (int) DB::table('carts')->where('id', $quote->cart_id)->where('user_id', $quote->user_id)
            ->value('group_checkout_scope');
        if ($scope === 0) {
            return null;
        }
        $group = RestaurantGroupOrder::query()->whereKey($scope)->where('user_id', $quote->user_id)->lockForUpdate()->first();
        if ($group === null || $group->status !== RestaurantGroupOrderStatus::Placing || $group->placed_order_id !== null) {
            throw new ConflictHttpException('PAYMENT_GROUP_NOT_AVAILABLE');
        }

        return $group;
    }

    private function quote(int $userId, string $quoteId): object
    {
        $quote = DB::table('commerce_checkout_quotes')->where('id', $quoteId)
            ->where('section', $this->section)->where('user_id', $userId)->lockForUpdate()->first();
        if ($quote === null || $quote->consumed_order_id !== null) {
            throw new ConflictHttpException('QUOTE_NOT_AVAILABLE');
        }

        return $quote;
    }

    private function selection(object $quote): array
    {
        $selection = json_decode($quote->selection, true, 32, JSON_THROW_ON_ERROR);

        return [
            'fulfillmentType' => $selection['fulfillmentType'], 'receiveMode' => $selection['receiveMode'],
            'scheduledAt' => $selection['scheduledAt'], 'couponCode' => $selection['couponCode'],
            'note' => $selection['note'], 'addressId' => $selection['addressId'],
        ];
    }

    private function fingerprint(object $quote): string
    {
        $amounts = json_decode($quote->amounts, true, 32, JSON_THROW_ON_ERROR);
        ksort($amounts);

        return hash('sha256', json_encode([$quote->id, $quote->cart_fingerprint, $this->selection($quote), $amounts, $quote->expires_at], JSON_THROW_ON_ERROR));
    }

    private function decimal(mixed $value): string
    {
        // Existing commerce pricing rounds server-owned totals to two decimal
        // places. Convert at that existing boundary; no client float accepted.
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            throw new ConflictHttpException('QUOTE_CHANGED');
        }

        return ShamCashAmount::normalize(number_format((float) $value, 2, '.', ''));
    }

    private function assertAmounts(array $expected, array $actual): void
    {
        foreach (['subtotal', 'discount', 'serviceFee', 'deliveryFee', 'total'] as $name) {
            if ($this->decimal($expected[$name] ?? null) !== $this->decimal($actual[$name] ?? null)) {
                throw new ConflictHttpException('QUOTE_CHANGED');
            }
        }
    }
}
