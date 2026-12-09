<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TEXTS = [
        'landing_title' => ['شو بدك ننظّف؟', 'شو الخدمة اللي بتحتاجها؟'],
        'event_step_3_title' => ['أيام المناسبة', 'موعد المناسبة وعنوانها'],
        'event_step_3_hint' => ['اختر تاريخ المناسبة والوقت والمدة.', 'اختر موعد المناسبة ومدتها وعنوان الخدمة.'],
    ];

    public function up(): void
    {
        $this->replaceDefaults(0, 1);
    }

    public function down(): void
    {
        $this->replaceDefaults(1, 0);
    }

    private function replaceDefaults(int $from, int $to): void
    {
        foreach (self::TEXTS as $key => $versions) {
            $query = DB::table('cleaning_booking_presentation')->where('key', $key);
            if ($query->value('text') === $versions[$from]) {
                $query->update(['text' => $versions[$to], 'updated_at' => now()]);
            }
        }
    }
};
