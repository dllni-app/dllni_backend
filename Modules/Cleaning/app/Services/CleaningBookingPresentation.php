<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Existing booking-screen copy only; never controls booking or pricing rules. */
final class CleaningBookingPresentation
{
    public const DEFINITIONS = [
        'landing_title' => ['label' => 'واجهة التنظيف: العنوان العام', 'text' => 'شو الخدمة اللي بتحتاجها؟'],
        'landing_hint' => ['label' => 'واجهة التنظيف: الشرح العام', 'text' => 'اختار الخدمة اللي بتناسبك، والباقي علينا.'],
        'event_step_1_title' => ['label' => 'المناسبات: عنوان التفاصيل', 'text' => 'تفاصيل المناسبة'],
        'event_step_1_hint' => ['label' => 'المناسبات: شرح التفاصيل', 'text' => 'حدد نوع المناسبة والخدمة المطلوبة.'],
        'event_step_2_title' => ['label' => 'المناسبات: عنوان المتطلبات', 'text' => 'المتطلبات والعنوان'],
        'event_step_2_hint' => ['label' => 'المناسبات: شرح المتطلبات', 'text' => 'حدد مكان المناسبة وأضف ملاحظاتك.'],
        'event_step_3_title' => ['label' => 'المناسبات: عنوان الموعد', 'text' => 'موعد المناسبة وعنوانها'],
        'event_step_3_hint' => ['label' => 'المناسبات: شرح الموعد', 'text' => 'اختر موعد المناسبة ومدتها وعنوان الخدمة.'],
        'event_step_4_title' => ['label' => 'المناسبات: عنوان الفريق', 'text' => 'فريق العمل'],
        'event_step_4_hint' => ['label' => 'المناسبات: شرح الفريق', 'text' => 'اختر عدد العمال وتفضيلاتك.'],
        'event_step_5_title' => ['label' => 'المناسبات: عنوان المراجعة', 'text' => 'مراجعة الطلب'],
        'event_step_5_hint' => ['label' => 'المناسبات: شرح المراجعة', 'text' => 'راجع التفاصيل والتكلفة النهائية قبل الدفع.'],
        'hourly_step_1_title' => ['label' => 'العامل بالساعة: عنوان التفاصيل', 'text' => 'تفاصيل الخدمة'],
        'hourly_step_1_hint' => ['label' => 'العامل بالساعة: شرح التفاصيل', 'text' => 'حدد العمل المطلوب والمدة والموعد المناسب لك.'],
        'hourly_step_2_title' => ['label' => 'العامل بالساعة: عنوان المراجعة', 'text' => 'مراجعة الطلب'],
        'hourly_step_2_hint' => ['label' => 'العامل بالساعة: شرح المراجعة', 'text' => 'راجع التفاصيل والتكلفة النهائية قبل الدفع.'],
        'landing_property_title' => ['label' => 'واجهة التنظيف: عنوان اختيار المكان', 'text' => 'وين بدك ننظّف؟'],
        'landing_property_hint' => ['label' => 'واجهة التنظيف: شرح اختيار المكان', 'text' => 'اختار المكان، والباقي علينا.'],
        'landing_occasion_title' => ['label' => 'واجهة التنظيف: عنوان المناسبات', 'text' => 'شو مناسبتك؟'],
        'landing_occasion_hint' => ['label' => 'واجهة التنظيف: شرح المناسبات', 'text' => 'خلّينا نساعدك وتستمتع بمناسبتك.'],
        'landing_hourly_title' => ['label' => 'واجهة التنظيف: عنوان العامل بالساعة', 'text' => 'مساعدة بالساعة'],
        'landing_hourly_payment_hint' => ['label' => 'واجهة التنظيف: شرح دفع العامل بالساعة', 'text' => 'السعر ثابت للمدة المحجوزة ويُدفع مسبقاً. أي تمديد يحتاج موافقتك ودفعاً منفصلاً.'],
        'landing_hourly_hint' => ['label' => 'واجهة التنظيف: شرح العامل بالساعة', 'text' => 'اختار الوقت اللي بناسبك.'],
        'room_count_title' => ['label' => 'اختيار الغرف', 'text' => 'شو بدك ننظّف؟'],
        'room_count_hint' => ['label' => 'شرح اختيار الغرف', 'text' => 'حدّد عدد المساحات المطلوبة.'],
        'room_size_title' => ['label' => 'اختيار المقاسات', 'text' => 'ما حجم كل غرفة؟'],
        'room_size_hint' => ['label' => 'شرح اختيار المقاسات', 'text' => 'اختَر الأقرب لمساحتك. علامة المساعدة توضّح الأمثلة.'],
        'mode_title' => ['label' => 'نوع التنظيف', 'text' => 'تنظيف يومي أم أعمق؟'],
        'mode_hint' => ['label' => 'شرح اختيار نوع التنظيف', 'text' => 'يمكنك اختيار نوع مختلف لكل غرفة.'],
        'regular_guide_title' => ['label' => 'دليل الحوسة: العنوان', 'text' => 'حوسة — تنظيف وترتيب يومي'],
        'regular_guide_text' => ['label' => 'دليل الحوسة: الشرح', 'text' => 'مناسبة للغرفة المرتبة نسبياً: ترتيب المكان، إزالة الغبار الظاهر، كنس ومسح الأرضيات وتنظيف الأسطح التي تُستخدم يومياً.'],
        'deep_guide_title' => ['label' => 'دليل التعزيل: العنوان', 'text' => 'تعزيل — تنظيف أعمق وأكثر تفصيلاً'],
        'deep_guide_text' => ['label' => 'دليل التعزيل: الشرح', 'text' => 'يشمل أعمال الحوسة، إضافة إلى الاهتمام بالزوايا والحواف والأماكن صعبة الوصول، والأوساخ والدهون أو الترسبات المتراكمة بحسب نوع الغرفة.'],
        'mode_extras_hint' => ['label' => 'توضيح نطاق التنظيف والخدمات الخاصة', 'text' => 'غسيل الكنب أو السجاد والتنظيفات التي تحتاج أدوات خاصة تحدد ضمن الخدمات المتخصصة.'],
        'materials_title' => ['label' => 'خطوة المواد', 'text' => 'المواد جاهزة عندك؟'],
        'materials_hint' => ['label' => 'شرح خطوة المواد', 'text' => 'هذه المتطلبات حسب غرفك ونوع التنظيف.'],
        'extras_title' => ['label' => 'خطوة الإضافات', 'text' => 'تفاصيل صغيرة، فرق كبير'],
        'extras_hint' => ['label' => 'شرح خطوة الإضافات', 'text' => 'خدمات اختيارية؛ يمكنك المتابعة من دون إضافة.'],
        'address_title' => ['label' => 'خطوة العنوان والموعد', 'text' => 'وين وإيمتى نجيك؟'],
        'address_hint' => ['label' => 'شرح خطوة العنوان والموعد', 'text' => 'العنوان والفريق ومواعيد التنظيف في مكان واحد.'],
        'review_title' => ['label' => 'خطوة المراجعة', 'text' => 'كل شيء جاهز للمراجعة'],
        'review_hint' => ['label' => 'شرح خطوة المراجعة', 'text' => 'راجع تفاصيلك والتكلفة قبل الدفع.'],
        'timed_title' => ['label' => 'تفاصيل الخدمة الزمنية', 'text' => 'حدد تفاصيل الخدمة'],
        'timed_hint' => ['label' => 'شرح الخدمة الزمنية', 'text' => 'اختر المدة والموعد وعدد العمال.'],
        'timed_address_hint' => ['label' => 'شرح عنوان الخدمة الزمنية', 'text' => 'أكّد عنوانك وتفضيلاتك.'],
        'timed_review_hint' => ['label' => 'شرح مراجعة الخدمة الزمنية', 'text' => 'راجع السعر قبل الدفع عبر شام كاش.'],
        'room_sizes_hint' => ['label' => 'توضيح مقاسات الغرف', 'text' => 'اختَر حجم كل غرفة على حدة.'],
        'extras_selection_hint' => ['label' => 'توضيح اختيار الخدمات الإضافية', 'text' => 'اختر الخدمات التي تحتاجها فقط.'],
        'workload_hint' => ['label' => 'توضيح السعر والمدة', 'text' => 'اختر نوع التنظيف والعدد المناسب. السعر النهائي يظهر في المراجعة.'],
        'workload_preview_hint' => ['label' => 'توضيح التقدير المبدئي', 'text' => 'تقدير أساسي حسب البنود ونطاقات التنظيف المختارة. لا يشمل بدل النقل أو الخصومات أو رسوم العمال الإضافيين أو إجمالي الحجز.'],
        'regular_label' => ['label' => 'اسم الحوسة', 'text' => 'حوسة'],
        'regular_hint' => ['label' => 'شرح الحوسة العام', 'text' => 'تنظيف اعتيادي للغرف والأسطح.'],
        'deep_label' => ['label' => 'اسم التعزيل', 'text' => 'تعزيل'],
        'deep_hint' => ['label' => 'شرح التعزيل العام', 'text' => 'تنظيف أعمق حسب التفاصيل التي تحددها.'],
        'material_supply_hint' => ['label' => 'توضيح احتساب المواد', 'text' => 'تكلفة المواد مستقلة عن مدة التنظيف وعدد العمال. الكميات يحددها النظام لكل يوم حجز.'],
        'hourly_hint' => ['label' => 'شرح العامل بالساعة', 'text' => 'اختر مدة العمل وعدد العمال. السعر ثابت للمدة المحجوزة ويُدفع مسبقاً. تمديد الوقت يتطلب موافقة ودفعاً منفصلاً.'],
        'event_hint' => ['label' => 'شرح المناسبة', 'text' => 'إذا تجاوزت مدة المناسبة 8 ساعات، نقسّمها إلى زيارات. يظهر السعر النهائي في المراجعة.'],
        'recurrence_hint' => ['label' => 'شرح الحجز الدوري', 'text' => 'اقتراح مواعيد أسبوعية فقط، دون تأكيد حجز أو سعر.'],
        'preferences_hint' => ['label' => 'شرح اختيار العنوان', 'text' => 'اختر عنوان الخدمة من عناوينك المحفوظة.'],
        'preview_hint' => ['label' => 'شرح معاينة الحجز', 'text' => 'اختر تفاصيل الخدمة والموعد المناسب، ثم راجع التكلفة قبل الدفع.'],
        'schedule_timed_hint' => ['label' => 'شرح تعديل موعد الخدمة', 'text' => 'تم اختيار موعد الخدمة ومدتها. لتعديلهما، ارجع إلى تفاصيل الخدمة.'],
        'schedule_event_hint' => ['label' => 'شرح تعديل مواعيد المناسبة', 'text' => 'تم اختيار مواعيد المناسبة. لتعديل المدة أو عدد العمال، ارجع إلى تفاصيل الخدمة.'],
        'schedule_recurring_hint' => ['label' => 'شرح تعديل الزيارات الدورية', 'text' => 'لتخطي زيارة أو تعديلها، استخدم بطاقة الحجز الدوري ثم اعتمد الجدول مجدداً.'],
        'pricing_hint' => ['label' => 'شرح التقدير المالي', 'text' => 'راجع السعر النهائي لخدماتك قبل الدفع. يظهر السعر المؤكد عند المتابعة.'],
        'payment_hint' => ['label' => 'شرح الدفع عبر شام كاش', 'text' => 'طريقة الدفع: شام كاش. لن يتم إنشاء الحجز قبل التحقق من الدفع.'],
    ];

    public static function texts(): array
    {
        $defaults = array_map(static fn (array $definition): string => $definition['text'], self::DEFINITIONS);
        if (! Schema::hasTable('cleaning_booking_presentation')) {
            return $defaults;
        }

        $stored = DB::table('cleaning_booking_presentation')->whereIn('key', array_keys($defaults))->pluck('text', 'key')->all();

        return array_replace($defaults, $stored);
    }

    public static function update(array $data): void
    {
        $validated = validator($data, array_fill_keys(array_keys(self::DEFINITIONS), ['required', 'string', 'max:1000']))->validate();
        if (array_diff(array_keys($data), array_keys(self::DEFINITIONS)) !== []) {
            throw ValidationException::withMessages(['copy' => 'Unknown booking presentation key.']);
        }
        DB::transaction(static function () use ($validated): void {
            foreach ($validated as $key => $text) {
                DB::table('cleaning_booking_presentation')->updateOrInsert(['key' => $key], ['text' => trim($text), 'updated_at' => now()]);
            }
        });
    }
}
