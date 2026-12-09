<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Cleaning\Services\CleaningBookingPresentation;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cleaning_booking_presentation', function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->text('text');
            $table->timestamp('updated_at')->nullable();
        });
        foreach (CleaningBookingPresentation::DEFINITIONS as $key => $definition) {
            DB::table('cleaning_booking_presentation')->insert(['key' => $key, 'text' => $definition['text'], 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cleaning_booking_presentation');
    }
};
