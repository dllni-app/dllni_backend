<?php

declare(strict_types=1);

namespace Modules\User\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;

/**
 * Restrictive references, not another reservation or financial ledger.
 * MySQL cascades do not run model observers or SQL triggers. Keep referenced
 * catalog resources and held/paid lines alive independently of their parents.
 */
final class CommercePaymentResourceProtection
{
    public const TABLE = 'commerce_payment_resource_refs';

    public const REFERENCES = [
        'restaurant_cart_item_id' => 'cart_items',
        'supermarket_cart_item_id' => 'sm_cart_items',
        'restaurant_order_item_id' => 'order_items',
        'supermarket_order_item_id' => 'sm_order_items',
        'restaurant_product_id' => 'products',
        'supermarket_product_id' => 'sm_products',
        'ingredient_id' => 'inventory_items',
        'restaurant_modifier_id' => 'modifiers',
        'supermarket_modifier_id' => 'sm_modifiers',
        'cart_modifier_link_id' => 'cart_item_modifier',
        'order_modifier_link_id' => 'order_item_modifier',
        'consumption_id' => 'restaurant_order_inventory_consumptions',
        'restaurant_coupon_id' => 'promo_codes',
        'supermarket_coupon_id' => 'sm_coupons',
        'platform_coupon_id' => 'platform_coupons',
    ];

    public function protectCart(string $checkoutId, string $section, array $reservation): void
    {
        $this->requireTransaction();
        $restaurant = $section === 'restaurant';
        $lines = DB::table($restaurant ? 'cart_items' : 'sm_cart_items')
            ->where('cart_id', $reservation['cartId'])->orderBy('id')->lockForUpdate()->get();
        $this->add($checkoutId, $section.'_cart_item_id', $lines->pluck('id')->all());
        $this->add($checkoutId, $section.'_product_id', $lines->pluck('product_id')->merge($lines->pluck('substitute_product_id'))->all());
        if (isset($reservation['coupon']['kind'], $reservation['coupon']['id'])) {
            $this->add($checkoutId, $reservation['coupon']['kind'].'_coupon_id', [$reservation['coupon']['id']]);
        }
        if ($restaurant) {
            $links = DB::table('cart_item_modifier')->whereIn('cart_item_id', $lines->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get();
            $this->add($checkoutId, 'cart_modifier_link_id', $links->pluck('id')->all());
            $this->add($checkoutId, 'restaurant_modifier_id', $links->pluck('modifier_id')->all());
            $this->add($checkoutId, 'ingredient_id', array_column($reservation['ingredients'], 'inventoryItemId'));
        } else {
            $this->add($checkoutId, 'supermarket_modifier_id', $lines->flatMap(
                static fn ($line): array => json_decode($line->modifier_ids ?? '[]', true, 32, JSON_THROW_ON_ERROR) ?? [],
            )->all());
        }
    }

    /** Keep catalog references through placement; release only cart-line references. */
    public function detachCartLines(string $checkoutId): void
    {
        $this->requireTransaction();
        DB::table(self::TABLE)->where('checkout_id', $checkoutId)->where(function ($query): void {
            $query->whereNotNull('restaurant_cart_item_id')->orWhereNotNull('supermarket_cart_item_id')
                ->orWhereNotNull('cart_modifier_link_id');
        })->delete();
    }

    public function protectOrder(Order|SmOrder $order): void
    {
        $this->requireTransaction();
        $restaurant = $order instanceof Order;
        $section = $restaurant ? 'restaurant' : 'supermarket';
        $checkoutId = $order->payment_checkout_id;
        $lines = DB::table($restaurant ? 'order_items' : 'sm_order_items')
            ->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
        $this->add($checkoutId, $section.'_order_item_id', $lines->pluck('id')->all());
        $this->add($checkoutId, $section.'_product_id', $lines->pluck('product_id')->merge($lines->pluck('substitute_product_id'))->all());
        $this->add($checkoutId, 'platform_coupon_id', [$order->platform_coupon_id]);
        $this->add($checkoutId, $section.'_coupon_id', [$restaurant ? $order->promo_code_id : $order->coupon_id]);
        if ($restaurant) {
            $links = DB::table('order_item_modifier')->whereIn('order_item_id', $lines->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get();
            $this->add($checkoutId, 'order_modifier_link_id', $links->pluck('id')->all());
            $this->add($checkoutId, 'restaurant_modifier_id', $links->pluck('modifier_id')->all());
            $consumption = DB::table('restaurant_order_inventory_consumptions')->where('order_id', $order->id)
                ->orderBy('id')->lockForUpdate()->get();
            $this->add($checkoutId, 'consumption_id', $consumption->pluck('id')->all());
            $this->add($checkoutId, 'ingredient_id', $consumption->pluck('inventory_item_id')->all());
        }
        // Supermarket modifiers are immutable snapshots after placement. Pending
        // modifier references are retained on the checkout for historical replay.
    }

    /** Only the authorized reduction writer may detach its removed line. */
    public function detachReducedLine(Order $order, int $itemId): void
    {
        $this->requireTransaction();
        $checkout = DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)
            ->lockForUpdate()->first();
        if ($checkout?->commerce_write_phase !== 'reducing') {
            throw new LogicException('PAYMENT_REDUCTION_REQUIRED');
        }
        $links = DB::table('order_item_modifier')->where('order_item_id', $itemId)->pluck('id');
        DB::table(self::TABLE)->where('checkout_id', $checkout->id)->where(function ($query) use ($itemId, $links): void {
            $query->where('restaurant_order_item_id', $itemId)->orWhereIn('order_modifier_link_id', $links);
        })->delete();
    }

    public function release(string $checkoutId): void
    {
        $this->requireTransaction();
        DB::table(self::TABLE)->where('checkout_id', $checkoutId)->delete();
    }

    private function add(string $checkoutId, string $column, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            if (! DB::table(self::TABLE)->where('checkout_id', $checkoutId)->where($column, $id)->exists()) {
                DB::table(self::TABLE)->insert(['checkout_id' => $checkoutId, $column => $id]);
            }
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('PAYMENT_RESOURCE_TRANSACTION_REQUIRED');
        }
    }
}
