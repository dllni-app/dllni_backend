<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $texts = [
            'landing_property_title' => 'وين بدك ننظّف؟',
            'landing_property_hint' => 'اختار المكان، والباقي علينا.',
            'landing_occasion_title' => 'شو مناسبتك؟',
            'landing_occasion_hint' => 'خلّينا نساعدك وتستمتع بمناسبتك.',
            'landing_hourly_title' => 'مساعدة بالساعة',
            'landing_hourly_hint' => 'اختار الوقت اللي بناسبك.',
        ];
        foreach ($texts as $key => $text) {
            DB::table('cleaning_booking_presentation')->insertOrIgnore([
                'key' => $key, 'text' => $text, 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('cleaning_booking_presentation')->whereIn('key', [
            'landing_property_title', 'landing_property_hint',
            'landing_occasion_title', 'landing_occasion_hint',
            'landing_hourly_title', 'landing_hourly_hint',
        ])->delete();
    }
};
