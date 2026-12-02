<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_bookings', function (Blueprint $table): void {
            $table->json('specific_worker_ids')->nullable();
            $table->timestamp('specific_worker_offer_expires_at')->nullable();
            $table->index(['status', 'specific_worker_offer_expires_at'], 'cleaning_selected_offer_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_bookings', function (Blueprint $table): void {
            $table->dropIndex('cleaning_selected_offer_expiry_idx');
            $table->dropColumn(['specific_worker_ids', 'specific_worker_offer_expires_at']);
        });
    }
};
