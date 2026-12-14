<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_financial_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('cleaning_financial_settings', 'cleaning_minimum_worker_wage')) {
                $table->decimal('cleaning_minimum_worker_wage', 12, 2)->default(0)->after('cleaning_minimum_order_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_financial_settings', function (Blueprint $table): void {
            if (Schema::hasColumn('cleaning_financial_settings', 'cleaning_minimum_worker_wage')) {
                $table->dropColumn('cleaning_minimum_worker_wage');
            }
        });
    }
};
