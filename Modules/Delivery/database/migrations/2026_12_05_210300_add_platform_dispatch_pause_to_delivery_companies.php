<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_companies', function (Blueprint $table): void {
            $table->timestamp('platform_dispatch_paused_at')->nullable();
            $table->string('platform_dispatch_pause_reason', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_companies', function (Blueprint $table): void {
            $table->dropColumn(['platform_dispatch_paused_at', 'platform_dispatch_pause_reason']);
        });
    }
};
