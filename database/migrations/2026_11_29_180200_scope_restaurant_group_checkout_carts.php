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
        Schema::table('carts', function (Blueprint $table): void {
            // Zero denotes a personal cart; a positive value denotes a frozen group.
            $table->unsignedBigInteger('group_checkout_scope')->default(0);
            $table->unique(['user_id', 'restaurant_id', 'group_checkout_scope'], 'carts_user_restaurant_group_unique');
        });
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropUnique('carts_user_restaurant_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('carts')->where('group_checkout_scope', '>', 0)->exists()) {
            throw new RuntimeException('Resolve frozen group checkouts before rollback.');
        }
        Schema::table('carts', function (Blueprint $table): void {
            $table->unique(['user_id', 'restaurant_id'], 'carts_user_restaurant_unique');
        });
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropUnique('carts_user_restaurant_group_unique');
            $table->dropColumn('group_checkout_scope');
        });
    }
};
