<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_financial_transactions', function (Blueprint $table): void {
            // Submission replay only. Historic payments have no invented identity.
            $table->uuid('settlement_intent')->nullable()->unique('dft_settlement_intent_unique');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_financial_transactions', function (Blueprint $table): void {
            $table->dropUnique('dft_settlement_intent_unique');
            $table->dropColumn('settlement_intent');
        });
    }
};
