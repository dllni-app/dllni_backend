<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_special_services', function (Blueprint $table): void {
            $table->string('icon_key', 100)->default('hero_sparkles');
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_special_services', function (Blueprint $table): void {
            $table->dropColumn('icon_key');
        });
    }
};
