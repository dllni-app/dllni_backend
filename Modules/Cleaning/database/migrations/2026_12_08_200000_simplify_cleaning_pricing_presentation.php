<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD_TEXT = 'الخصم لا يشمل المواصلات ولا رسم العمال الإضافيين. التقدير وحده لا يمثل عرض سعر أو حجز أي زيارة.';
    private const NEW_TEXT = 'راجع السعر النهائي لخدماتك قبل الدفع. يظهر السعر المؤكد عند المتابعة.';

    public function up(): void
    {
        $this->replace(self::OLD_TEXT, self::NEW_TEXT);
    }

    public function down(): void
    {
        $this->replace(self::NEW_TEXT, self::OLD_TEXT);
    }

    private function replace(string $from, string $to): void
    {
        if (Schema::hasTable('cleaning_booking_presentation')) {
            DB::table('cleaning_booking_presentation')->where('key', 'pricing_hint')
                ->where('text', $from)->update(['text' => $to, 'updated_at' => now()]);
        }
    }
};