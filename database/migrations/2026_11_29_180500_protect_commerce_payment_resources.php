<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;
use Modules\User\Services\CommercePaymentResourceProtection;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_payment_checkouts', function (Blueprint $table): void {
            $table->string('commerce_write_phase', 16)->nullable();
        });
        Schema::create(CommercePaymentResourceProtection::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('checkout_id')->constrained('customer_payment_checkouts')->restrictOnDelete();
            foreach (CommercePaymentResourceProtection::REFERENCES as $column => $target) {
                $table->foreignId($column)->nullable();
                $table->index($column, 'cpref_'.$column.'_idx');
                $table->foreign($column, 'cpref_'.$column.'_fk')->references('id')->on($target)->restrictOnDelete();
            }
        });

        // Backfill only actually linked records. Historical cash orders stay
        // unchanged; no payment or price evidence is reconstructed.
        $protection = app(CommercePaymentResourceProtection::class);
        DB::table('customer_payment_checkouts')->where(function ($query): void {
            $query->whereNotNull('held_restaurant_cart_id')->orWhereNotNull('held_supermarket_cart_id');
        })->orderBy('id')->chunkById(100, function ($checkouts) use ($protection): void {
            foreach ($checkouts as $checkout) {
                DB::transaction(fn () => $protection->protectCart($checkout->id, $checkout->section,
                    json_decode($checkout->reservation_reference, true, 32, JSON_THROW_ON_ERROR)));
            }
        });
        foreach ([Order::class, SmOrder::class] as $model) {
            $model::query()->whereNotNull('payment_checkout_id')->chunkById(100, function ($orders) use ($protection): void {
                foreach ($orders as $order) {
                    DB::transaction(fn () => $protection->protectOrder($order));
                }
            });
        }

        // Target raw/bulk writers too. The existing scoped application grant
        // sets the phase only inside its locked transaction. FK references,
        // rather than triggers alone, protect against MySQL cascading deletes.
        foreach ([
            ['cart_items', 'cart_id', 'carts', 'restaurant'],
            ['sm_cart_items', 'cart_id', 'sm_carts', 'supermarket'],
        ] as [$table, $parent, $cart, $section]) {
            $check = fn (string $row): string => "EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.held_{$section}_cart_id = {$row}.{$parent})";
            $this->lineTriggers($table, $check);
            $fields = array_intersect(['user_id', 'restaurant_id', 'store_id', 'group_checkout_scope', 'payment_hold_checkout_id'], Schema::getColumnListing($cart));
            $changes = implode(' OR ', array_map(fn (string $field): string => $this->changed($field), $fields));
            $this->trigger($cart, 'update', "EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.held_{$section}_cart_id = OLD.id) AND ({$changes})");
        }
        $this->lineTriggers('cart_item_modifier', fn (string $row): string => "EXISTS (SELECT 1 FROM cart_items i JOIN customer_payment_checkouts c ON c.held_restaurant_cart_id = i.cart_id WHERE i.id = {$row}.cart_item_id)");
        foreach ([
            ['order_items', 'orders'],
            ['sm_order_items', 'sm_orders'],
        ] as [$table, $parent]) {
            $this->lineTriggers($table, fn (string $row): string => "EXISTS (SELECT 1 FROM {$parent} o JOIN customer_payment_checkouts c ON c.id = o.payment_checkout_id WHERE o.id = {$row}.order_id AND COALESCE(c.commerce_write_phase, '') NOT IN ('finalizing', 'reducing'))");
        }
        $this->lineTriggers('order_item_modifier', fn (string $row): string => "EXISTS (SELECT 1 FROM order_items i JOIN orders o ON o.id = i.order_id JOIN customer_payment_checkouts c ON c.id = o.payment_checkout_id WHERE i.id = {$row}.order_item_id AND COALESCE(c.commerce_write_phase, '') NOT IN ('finalizing', 'reducing'))");

        foreach (['orders' => 'restaurant', 'sm_orders' => 'supermarket'] as $table => $section) {
            $this->trigger($table, 'insert', "NEW.payment_checkout_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.id = NEW.payment_checkout_id AND c.section = '{$section}' AND c.commerce_write_phase = 'finalizing')");
            $identity = $this->changed('payment_checkout_id');
            $fields = array_intersect(['user_id', 'customer_id', 'restaurant_id', 'store_id', 'subtotal', 'discount_amount',
                'service_fee', 'tax_amount', 'delivery_fee', 'total_amount', 'promotion_discount_amount', 'original_items_subtotal',
                'cancellation_policy_id', 'cancellation_fee_amount', 'cancellation_policy_snapshot'],
                Schema::getColumnListing($table));
            $changes = implode(' OR ', array_map(fn (string $field): string => $this->changed($field), $fields));
            $phase = "NOT EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.id = OLD.payment_checkout_id AND c.commerce_write_phase = 'reducing')";
            $cancellation = "NEW.status = 'cancelled' AND OLD.status <> 'cancelled' AND OLD.total_amount > 0 AND NOT EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.id = OLD.payment_checkout_id AND (c.exception_code = 'DELIVERY_CANCELLATION_REFUND_REVIEW' OR EXISTS (SELECT 1 FROM customer_payment_refunds r WHERE r.checkout_id = c.id AND r.intent_key = ".($this->mysql() ? "CONCAT('commerce-cancel-{$section}-', OLD.id)" : "'commerce-cancel-{$section}-' || OLD.id").')))';
            $this->trigger($table, 'update', "{$identity} OR (OLD.payment_checkout_id IS NOT NULL AND (((".$changes.") AND {$phase}) OR ({$cancellation})))");
        }
    }

    public function down(): void
    {
        if (DB::table(CommercePaymentResourceProtection::TABLE)->exists()) {
            throw new RuntimeException('Cannot remove protected commerce resources.');
        }
        foreach (['carts', 'sm_carts', 'cart_items', 'sm_cart_items', 'cart_item_modifier', 'order_items', 'sm_order_items', 'order_item_modifier', 'orders', 'sm_orders'] as $table) {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS cpguard_{$table}_{$event}");
            }
        }
        Schema::dropIfExists(CommercePaymentResourceProtection::TABLE);
        Schema::table('customer_payment_checkouts', fn (Blueprint $table) => $table->dropColumn('commerce_write_phase'));
    }

    private function lineTriggers(string $table, Closure $condition): void
    {
        $this->trigger($table, 'insert', $condition('NEW'));
        $this->trigger($table, 'update', '('.$condition('OLD').') OR ('.$condition('NEW').')');
        $this->trigger($table, 'delete', $condition('OLD'));
    }

    private function trigger(string $table, string $event, string $condition): void
    {
        $name = "cpguard_{$table}_{$event}";
        if ($this->mysql()) {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PAYMENT_RESOURCE_IMMUTABLE'; END IF; END");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'PAYMENT_RESOURCE_IMMUTABLE'); END");
        }
    }

    private function mysql(): bool
    {
        return DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb';
    }

    private function changed(string $column): string
    {
        return $this->mysql() ? "NOT (OLD.{$column} <=> NEW.{$column})" : "OLD.{$column} IS NOT NEW.{$column}";
    }
};
