<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Approved booking prototype copy. Preserve administrator-edited text.
return new class extends Migration
{
    private const COPY = [
        'room_count_hint' => ['اختر أنواع الغرف وعددها.', 'حدّد عدد المساحات المطلوبة.'],
        'room_size_title' => ['حدد مقاسات الغرف', 'ما حجم كل غرفة؟'],
        'room_size_hint' => ['وزّع الغرف حسب حجمها.', 'اختَر الأقرب لمساحتك. علامة المساعدة توضّح الأمثلة.'],
        'room_sizes_hint' => ['حدد عدد الغرف الصغيرة والمتوسطة والكبيرة.', 'اختَر حجم كل غرفة على حدة.'],
        'materials_hint' => ['حدد طريقة تأمين المواد.', 'هذه المتطلبات حسب غرفك ونوع التنظيف.'],
        'extras_hint' => ['خدمات ومعدات اختيارية حسب حاجتك.', 'خدمات اختيارية؛ يمكنك المتابعة من دون إضافة.'],
        'address_hint' => ['العنوان والفريق والمواعيد.', 'العنوان والفريق ومواعيد التنظيف في مكان واحد.'],
        'review_hint' => ['راجع التفاصيل والتكلفة قبل الدفع.', 'راجع تفاصيلك والتكلفة قبل الدفع.'],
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
            DB::table('cleaning_booking_presentation')
                ->where('key', $key)
                ->where('text', $reverse ? $new : $old)
                ->update(['text' => $reverse ? $old : $new, 'updated_at' => now()]);
        }
    }
};