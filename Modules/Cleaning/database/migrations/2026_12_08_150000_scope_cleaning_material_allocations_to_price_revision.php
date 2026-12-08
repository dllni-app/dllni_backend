<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_booking_materials', function (Blueprint $table): void {
            $table->unsignedInteger('allocation_revision')->default(1);
            $table->unique(['cleaning_booking_id', 'cleaning_material_id', 'allocation_revision'], 'clean_book_material_revision_unique');
        });
        Schema::table('cleaning_booking_materials', function (Blueprint $table): void {
            $table->dropUnique('clean_book_material_unique');
        });
        // Before this migration there could only be one material line per
        // product and booking. Existing V3 allocations belong to that booking's
        // accepted revision; never regenerate inventory movement evidence.
        DB::table('cleaning_bookings')->where('contract_version', 'v3')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('cleaning_booking_materials')
                ->whereColumn('cleaning_booking_id', 'cleaning_bookings.id'))
            ->select('id')->chunkById(200, function ($bookings): void {
                foreach ($bookings as $booking) {
                    $revision = DB::table('cleaning_booking_sessions')->where('cleaning_booking_id', $booking->id)
                        ->where('status', '!=', 'superseded')->max('price_revision');
                    if ((int) $revision > 1) {
                        DB::table('cleaning_booking_materials')->where('cleaning_booking_id', $booking->id)
                            ->update(['allocation_revision' => (int) $revision]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (DB::table('cleaning_booking_materials')->select('cleaning_booking_id', 'cleaning_material_id')
            ->groupBy('cleaning_booking_id', 'cleaning_material_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Cannot remove allocation revision while historical material allocations exist.');
        }
        Schema::table('cleaning_booking_materials', function (Blueprint $table): void {
            $table->unique(['cleaning_booking_id', 'cleaning_material_id'], 'clean_book_material_unique');
            $table->dropUnique('clean_book_material_revision_unique');
            $table->dropColumn('allocation_revision');
        });
    }
};
