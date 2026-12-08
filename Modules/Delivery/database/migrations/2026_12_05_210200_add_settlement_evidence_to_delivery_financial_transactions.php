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
            // Old entries remain unverified; no fabricated receipt identities.
            $table->string('settlement_evidence_reference', 160)->nullable();
            $table->char('settlement_evidence_key', 64)->nullable()->unique('dft_settlement_evidence_unique');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_financial_transactions', function (Blueprint $table): void {
            $table->dropUnique('dft_settlement_evidence_unique');
            $table->dropColumn(['settlement_evidence_reference', 'settlement_evidence_key']);
        });
    }
};
