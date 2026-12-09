<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_v3_visit_dispatches', function (Blueprint $table): void {
            $table->json('preferred_worker_ids')->nullable();
            $table->string('preferred_phase', 20)->nullable();
            $table->timestamp('preferred_deadline_at')->nullable();
            $table->timestamp('preferred_decision_until')->nullable();
            $table->index(['preferred_phase', 'preferred_deadline_at'], 'cv3_preferred_due_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('cleaning_v3_visit_dispatches')->whereNotNull('preferred_phase')->exists()) {
            throw new RuntimeException('Preferred-worker decisions must be preserved.');
        }
        Schema::table('cleaning_v3_visit_dispatches', function (Blueprint $table): void {
            $table->dropIndex('cv3_preferred_due_idx');
            $table->dropColumn(['preferred_worker_ids', 'preferred_phase', 'preferred_deadline_at', 'preferred_decision_until']);
        });
    }
};
