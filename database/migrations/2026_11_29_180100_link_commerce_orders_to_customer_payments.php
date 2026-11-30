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
        Schema::table('commerce_checkout_quotes', function (Blueprint $table): void {
            $table->string('payment_coupon_kind', 16)->nullable();
            $table->unsignedBigInteger('payment_coupon_id')->nullable();
            $table->uuid('payment_coupon_checkout_id')->nullable()->unique();
            $table->index(['payment_coupon_kind', 'payment_coupon_id'], 'commerce_quote_payment_coupon_idx');
        });
        foreach (['carts', 'sm_carts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // The domain reservation is made before the payment checkout
                // is inserted, in the same transaction. The marker is cleared
                // only by expiry or successful placement.
                $table->uuid('payment_hold_checkout_id')->nullable()->unique();
            });
        }
        foreach (['orders', 'sm_orders'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignUuid('payment_checkout_id')->nullable()->unique()
                    ->constrained('customer_payment_checkouts')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('commerce_checkout_quotes')->whereNotNull('payment_coupon_checkout_id')->exists()) {
            throw new RuntimeException('Cannot remove unresolved coupon reservations.');
        }
        foreach (['carts', 'sm_carts'] as $name) {
            if (DB::table($name)->whereNotNull('payment_hold_checkout_id')->exists()) {
                throw new RuntimeException('Cannot remove unresolved payment reservations.');
            }
        }
        foreach (['orders', 'sm_orders'] as $name) {
            if (DB::table($name)->whereNotNull('payment_checkout_id')->exists()) {
                throw new RuntimeException('Cannot remove linked electronic payment history.');
            }
        }
        foreach (['carts', 'sm_carts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropUnique(['payment_hold_checkout_id']);
                $table->dropColumn('payment_hold_checkout_id');
            });
        }
        Schema::table('commerce_checkout_quotes', function (Blueprint $table): void {
            $table->dropIndex('commerce_quote_payment_coupon_idx');
            $table->dropUnique(['payment_coupon_checkout_id']);
            $table->dropColumn(['payment_coupon_kind', 'payment_coupon_id', 'payment_coupon_checkout_id']);
        });
        foreach (['orders', 'sm_orders'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropForeign(['payment_checkout_id']);
                $table->dropUnique(['payment_checkout_id']);
                $table->dropColumn('payment_checkout_id');
            });
        }
    }
};
