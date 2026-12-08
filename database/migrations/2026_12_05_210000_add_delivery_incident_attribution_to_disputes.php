<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            // Nullable for historic records; never infer old liability from the current driver.
            $table->unsignedBigInteger('delivery_incident_company_id')->nullable();
            $table->unsignedBigInteger('delivery_incident_driver_id')->nullable();
            $table->unsignedBigInteger('delivery_incident_assignment_id')->nullable();
            $table->index(['booking_type', 'delivery_incident_driver_id', 'status'], 'disputes_delivery_incident_driver_idx');
        });
    }

    public function down(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            $table->dropIndex('disputes_delivery_incident_driver_idx');
            $table->dropColumn(['delivery_incident_company_id', 'delivery_incident_driver_id', 'delivery_incident_assignment_id']);
        });
    }
};
