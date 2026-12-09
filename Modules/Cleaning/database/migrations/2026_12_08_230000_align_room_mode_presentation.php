<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COPY = [
        'mode_title' => ['اختَر نوع التنظيف', 'تنظيف يومي أم أعمق؟'],
        'mode_hint' => ['اختر التنظيف المناسب والفريق.', 'يمكنك اختيار نوع مختلف لكل غرفة.'],
    ];

    public function up(): void
    {
        $this->apply(false);
    }

    public function down(): void
    {
        $this->apply(true);
    }

    private function apply(bool $reverse): void
    {
        if (! Schema::hasTable('cleaning_booking_presentation')) {
            return;
        }
        foreach (self::COPY as $key => [$old, $new]) {
            DB::table('cleaning_booking_presentation')->where('key', $key)
                ->where('text', $reverse ? $new : $old)
                ->update(['text' => $reverse ? $old : $new, 'updated_at' => now()]);
        }
    }
};
