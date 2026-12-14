<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_room_types', function (Blueprint $table): void {
            $table->json('area_measurement_draft')->nullable();
        });
        Schema::table('cleaning_home_types', function (Blueprint $table): void {
            $table->json('area_pricing_draft')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_home_types', function (Blueprint $table): void {
            $table->dropColumn('area_pricing_draft');
        });
        Schema::table('cleaning_room_types', function (Blueprint $table): void {
            $table->dropColumn('area_measurement_draft');
        });
    }
};
