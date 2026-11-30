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
            $table->foreignId('protected_restaurant_id')->nullable();
            $table->foreign('protected_restaurant_id', 'cp_restaurant_fk')->references('id')->on('restaurants')->restrictOnDelete();
            $table->foreignId('protected_supermarket_store_id')->nullable();
            $table->foreign('protected_supermarket_store_id', 'cp_supermarket_store_fk')->references('id')->on('sm_stores')->restrictOnDelete();
        });
        // Use actual linked carts/orders rather than inferring payment from legacy history.
        foreach (['restaurant' => ['carts', 'orders', 'restaurant_id', 'protected_restaurant_id'],
            'supermarket' => ['sm_carts', 'sm_orders', 'store_id', 'protected_supermarket_store_id']] as $section => [$carts, $orders, $merchant, $column]) {
            foreach (DB::table($carts)->whereNotNull('payment_hold_checkout_id')->cursor() as $cart) {
                DB::table('customer_payment_checkouts')->where('id', $cart->payment_hold_checkout_id)->where('section', $section)
                    ->update([$column => $cart->{$merchant}]);
            }
            foreach (DB::table($orders)->whereNotNull('payment_checkout_id')->cursor() as $order) {
                DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->where('section', $section)
                    ->update([$column => $order->{$merchant}]);
            }
        }
    }

    public function down(): void
    {
        if (DB::table('customer_payment_checkouts')->whereNotNull('protected_restaurant_id')->orWhereNotNull('protected_supermarket_store_id')->exists()) {
            throw new RuntimeException('Cannot remove protected commerce merchant references.');
        }
        Schema::table('customer_payment_checkouts', function (Blueprint $table): void {
            foreach (['protected_restaurant_id' => 'cp_restaurant_fk', 'protected_supermarket_store_id' => 'cp_supermarket_store_fk'] as $column => $name) {
                $table->dropForeign(DB::getDriverName() === 'sqlite' ? [$column] : $name);
                $table->dropColumn($column);
            }
        });
    }
};
