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
        Schema::table('cleaning_bookings', function (Blueprint $table): void {
            $table->foreignUuid('payment_checkout_id')->nullable();
            $table->foreign('payment_checkout_id', 'cl_booking_payment_fk')
                ->references('id')->on('customer_payment_checkouts')->restrictOnDelete();
            // Assigned transactionally before the delta checkout is inserted.
            $table->uuid('payment_change_hold_id')->nullable()->unique('cl_booking_change_hold_uq');
        });
        Schema::table('cleaning_booking_quotes', function (Blueprint $table): void {
            // Assigned before the checkout is inserted in the same transaction.
            $table->uuid('payment_hold_checkout_id')->nullable()->unique('cl_quote_payment_hold_uq');
            $table->foreignId('payment_coupon_id')->nullable();
            $table->foreign('payment_coupon_id', 'cl_quote_coupon_hold_fk')->references('id')->on('platform_coupons')->restrictOnDelete();
        });
        Schema::table('customer_payment_allocations', function (Blueprint $table): void {
            $table->foreignId('cleaning_booking_id')->nullable();
            $table->foreign('cleaning_booking_id', 'cl_payment_allocation_booking_fk')
                ->references('id')->on('cleaning_bookings')->restrictOnDelete();
        });
        Schema::table('cleaning_equipment_reservations', function (Blueprint $table): void {
            $table->uuid('payment_quote_id')->nullable()->index('cl_equip_payment_quote_idx');
            $table->foreign('payment_quote_id', 'cl_equip_payment_quote_fk')->references('id')->on('cleaning_booking_quotes')->restrictOnDelete();
        });
        Schema::table('cleaning_v3_live_extension_quotes', function (Blueprint $table): void {
            $table->uuid('payment_checkout_id')->nullable()->unique('cl_extension_payment_uq');
        });
    }

    public function down(): void
    {
        if (DB::table('cleaning_bookings')->whereNotNull('payment_checkout_id')->exists()
            || DB::table('cleaning_bookings')->whereNotNull('payment_change_hold_id')->exists()
            || DB::table('cleaning_v3_live_extension_quotes')->whereNotNull('payment_checkout_id')->exists()
            || DB::table('cleaning_booking_quotes')->whereNotNull('payment_hold_checkout_id')->exists()
            || DB::table('customer_payment_allocations')->whereNotNull('cleaning_booking_id')->exists()
            || DB::table('cleaning_equipment_reservations')->whereNotNull('payment_quote_id')->exists()) {
            throw new RuntimeException('Cannot remove cleaning payment history.');
        }
        Schema::table('cleaning_v3_live_extension_quotes', function (Blueprint $table): void {
            $table->dropUnique('cl_extension_payment_uq');
            $table->dropColumn('payment_checkout_id');
        });
        foreach ([
            'cleaning_equipment_reservations' => ['payment_quote_id' => 'cl_equip_payment_quote_fk'],
            'customer_payment_allocations' => ['cleaning_booking_id' => 'cl_payment_allocation_booking_fk'],
            'cleaning_booking_quotes' => ['payment_coupon_id' => 'cl_quote_coupon_hold_fk'],
            'cleaning_bookings' => ['payment_checkout_id' => 'cl_booking_payment_fk'],
        ] as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $table): void {
                foreach ($columns as $column => $name) {
                    $blueprint->dropForeign(DB::getDriverName() === 'sqlite' ? [$column] : $name);
                    $blueprint->dropColumn($column);
                }
                if ($table === 'cleaning_booking_quotes') {
                    $blueprint->dropUnique('cl_quote_payment_hold_uq');
                    $blueprint->dropColumn('payment_hold_checkout_id');
                }
                if ($table === 'cleaning_bookings') {
                    $blueprint->dropUnique('cl_booking_change_hold_uq');
                    $blueprint->dropColumn('payment_change_hold_id');
                }
            });
        }
    }
};
