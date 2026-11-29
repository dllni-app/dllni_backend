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
        Schema::table('cleaning_v3_operational_approvals', function (Blueprint $table): void {
            // Null actor denotes a system decision, not a customer's approval
            // or an administrator impersonated by the booking request.
            $table->unsignedBigInteger('approved_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('cleaning_v3_operational_approvals')->whereNull('approved_by')->exists()) {
            throw new RuntimeException('Cannot erase automatic admission history.');
        }
        Schema::table('cleaning_v3_operational_approvals', function (Blueprint $table): void {
            $table->unsignedBigInteger('approved_by')->nullable(false)->change();
        });
    }
};
