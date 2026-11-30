<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_payment_checkouts', function (Blueprint $table): void {
            $table->foreignId('held_restaurant_cart_id')->nullable()->unique()->constrained('carts')->restrictOnDelete();
            $table->foreignId('held_supermarket_cart_id')->nullable()->unique()->constrained('sm_carts')->restrictOnDelete();
        });
        Schema::table('customer_payment_allocations', function (Blueprint $table): void {
            $table->foreignId('restaurant_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('supermarket_order_id')->nullable()->unique()->constrained('sm_orders')->restrictOnDelete();
        });
        // Backfill actual linked records only; do not infer payment from old cash orders.
        foreach (['restaurant' => 'carts', 'supermarket' => 'sm_carts'] as $section => $cartTable) {
            foreach (DB::table($cartTable)->whereNotNull('payment_hold_checkout_id')->cursor() as $cart) {
                $updated = DB::table('customer_payment_checkouts')->where('id', $cart->payment_hold_checkout_id)
                    ->where('section', $section)->where('user_id', $cart->user_id)
                    ->where('subject', 'cart:'.$cart->id)->update(['held_'.$section.'_cart_id' => $cart->id]);
                if ($updated !== 1) {
                    throw new RuntimeException('Invalid pending commerce payment reference.');
                }
            }
        }
        foreach (['restaurant' => 'orders', 'supermarket' => 'sm_orders'] as $section => $orderTable) {
            foreach (DB::table($orderTable)->whereNotNull('payment_checkout_id')->cursor() as $order) {
                $updated = DB::table('customer_payment_allocations')->where('checkout_id', $order->payment_checkout_id)
                    ->where('target_type', $section.'_order')->where('target_id', (string) $order->id)
                    ->update([$section.'_order_id' => $order->id]);
                if ($updated !== 1) {
                    throw new RuntimeException('Invalid paid commerce allocation reference.');
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::table('customer_payment_checkouts')->whereNotNull('held_restaurant_cart_id')->orWhereNotNull('held_supermarket_cart_id')->exists()
            || DB::table('customer_payment_allocations')->whereNotNull('restaurant_order_id')->orWhereNotNull('supermarket_order_id')->exists()) {
            throw new RuntimeException('Cannot remove protected payment references.');
        }
        Schema::table('customer_payment_allocations', function (Blueprint $table): void {
            foreach (['restaurant_order_id', 'supermarket_order_id'] as $column) {
                $table->dropForeign([$column]);
                $table->dropUnique([$column]);
                $table->dropColumn($column);
            }
        });
        Schema::table('customer_payment_checkouts', function (Blueprint $table): void {
            foreach (['held_restaurant_cart_id', 'held_supermarket_cart_id'] as $column) {
                $table->dropForeign([$column]);
                $table->dropUnique([$column]);
                $table->dropColumn($column);
            }
        });
    }
};
