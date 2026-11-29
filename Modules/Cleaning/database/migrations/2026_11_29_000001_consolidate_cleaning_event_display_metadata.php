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
        Schema::table('cleaning_event_types', function (Blueprint $table): void {
            $table->string('icon_key', 80)->nullable();
            $table->text('description')->nullable();
        });

        // Migrate presentation metadata to the existing event definitions.
        // Do not delete old cards or change any historical booking identifiers.
        $cards = DB::table('cleaning_home_types')->where('section', 'occasion')
            ->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get()->groupBy('booking_value');
        foreach ($cards as $slug => $group) {
            $card = $group->firstWhere('code', $slug) ?? $group->first();
            $event = DB::table('cleaning_event_types')->where('slug', $slug)->first();
            $data = [
                'name' => $card->title,
                'icon_key' => $card->icon_key ?: $slug,
                'description' => $card->description,
                'sort_order' => $card->sort_order,
                'is_active' => (bool) $card->is_active && ($event === null || (bool) $event->is_active),
                'updated_at' => now(),
            ];
            if ($event !== null) {
                DB::table('cleaning_event_types')->where('id', $event->id)->update($data);
            } else {
                DB::table('cleaning_event_types')->insert($data + ['slug' => $slug, 'created_at' => now()]);
            }
        }
        DB::table('cleaning_event_types')->whereNull('icon_key')->update(['icon_key' => DB::raw('slug')]);
    }

    public function down(): void
    {
        Schema::table('cleaning_event_types', function (Blueprint $table): void {
            $table->dropColumn(['icon_key', 'description']);
        });
    }
};
