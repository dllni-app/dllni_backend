<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worker_latest_locations', function (Blueprint $table): void {
            $table->decimal('latitude', 10, 8)->nullable()->change();
            $table->decimal('longitude', 11, 8)->nullable()->change();
            $table->timestamp('recorded_at')->nullable()->change();
            $table->boolean('location_services_enabled')->default(true)->after('recorded_at');
            $table->string('permission_state', 32)->nullable()->after('location_services_enabled');
            $table->timestamp('location_disabled_at')->nullable()->after('permission_state');
            $table->timestamp('last_heartbeat_at')->nullable()->after('location_disabled_at');
            $table->decimal('accuracy_m', 8, 2)->nullable()->after('last_heartbeat_at');
            $table->string('app_state', 24)->nullable()->after('accuracy_m');
        });
    }

    public function down(): void
    {
        Schema::table('worker_latest_locations', function (Blueprint $table): void {
            $table->dropColumn([
                'location_services_enabled',
                'permission_state',
                'location_disabled_at',
                'last_heartbeat_at',
                'accuracy_m',
                'app_state',
            ]);
        });
    }
};
