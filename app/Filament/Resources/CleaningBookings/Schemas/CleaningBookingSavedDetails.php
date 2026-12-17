<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Schemas;

use App\Models\Worker;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Support\WorkerRoomAssignmentPlanner;

final class CleaningBookingSavedDetails
{
    /** @return array<int, TextEntry> */
    public static function addressEntries(): array
    {
        return [
            self::entry('full_address', 'العنوان الكامل', fn (CleaningBooking $record) => self::detail($record, 'full_address', 'address'))->columnSpanFull(),
            self::entry('location_name', 'اسم الموقع لدى العميل', fn (CleaningBooking $record) => self::detail($record, 'location_name', 'locationName')),
            self::entry('building', 'البناء', fn (CleaningBooking $record) => self::detail($record, 'building')),
            self::entry('floor', 'الطابق', fn (CleaningBooking $record) => self::detail($record, 'floor')),
            self::entry('apartment', 'رقم الشقة', fn (CleaningBooking $record) => self::detail($record, 'apartment')),
            self::entry('address_notes', 'تفاصيل العنوان الأخرى', fn (CleaningBooking $record) => self::detail($record, 'address_notes', 'notes'))->columnSpanFull(),
        ];
    }

    public static function addressSection(): Section
    {
        return Section::make('الموقع والعنوان')
            ->schema([
                self::entry('neighborhood', 'الحي', fn (CleaningBooking $record) => $record->neighborhood?->name_ar ?: $record->neighborhood?->name_en ?: $record->neighborhood_name),
                self::entry('neighborhood_name', 'اسم المنطقة المحفوظ', fn (CleaningBooking $record) => $record->neighborhood_name),
                self::entry('latitude', 'خط العرض', fn (CleaningBooking $record) => $record->address_latitude),
                self::entry('longitude', 'خط الطول', fn (CleaningBooking $record) => $record->address_longitude),
                ...self::addressEntries(),
            ])->columns(2);
    }

    /** @return array<int, Section> */
    public static function sections(): array
    {
        return [
            Section::make('تفاصيل الخدمة المحفوظة')
                ->description('بيانات الطلب المسجلة عند الحجز، للعرض فقط.')
                ->schema([
                    self::entry('gender', 'الجنس المطلوب للعاملين', fn (CleaningBooking $record) => match (self::enumValue($record->gender_preference)) {
                        'male' => 'ذكور', 'female' => 'إناث', 'any' => 'لا يوجد تفضيل', default => null,
                    }),
                    self::entry('mode', 'نمط التنظيف', fn (CleaningBooking $record) => match (self::detail($record, 'cleaning_mode')) {
                        'regular' => 'تنظيف عادي', 'deep' => 'تنظيف عميق', default => null,
                    }),
                    self::entry('sqm', 'المساحة التقديرية (م²)', fn (CleaningBooking $record) => $record->estimated_sqm)->visible(fn (CleaningBooking $record): bool => ! $record->isEventAssistanceBooking()),
                    self::entry('hours', 'ساعات العمل التقديرية', fn (CleaningBooking $record) => $record->estimated_hours),
                    self::entry('total_hours', 'إجمالي ساعات العمل المسجلة', fn (CleaningBooking $record) => $record->total_hours),
                    self::entry('terms', 'الموافقة على الشروط', fn (CleaningBooking $record) => self::yesNo($record->terms_accepted)),
                    self::entry('rooms', 'الغرف والأحجام المسجلة', self::rooms(...))->visible(fn (CleaningBooking $record): bool => ! $record->isEventAssistanceBooking())->listWithLineBreaks()->columnSpanFull(),
                    self::entry('services', 'الخدمات المطلوبة', fn (CleaningBooking $record) => $record->cleaning_services ?? [])->listWithLineBreaks()->columnSpanFull(),
                    self::entry('catalog_services', 'الخدمات المرتبطة بالحجز', fn (CleaningBooking $record) => $record->services->map(fn ($service): string => sprintf('%s — %s × %s ل.س = %s ل.س', $service->name, $service->pivot->quantity, $service->pivot->unit_price, $service->pivot->total_price))->all())->listWithLineBreaks()->columnSpanFull(),
                    self::entry('addons', 'الإضافات المسجلة', fn (CleaningBooking $record) => $record->addons->map(fn ($addon): string => sprintf('%s — %s × %s ل.س = %s ل.س', $addon->serviceAddon?->name ?? '#'.$addon->service_addon_id, $addon->quantity, $addon->unit_price, $addon->total_price))->all())->listWithLineBreaks()->columnSpanFull(),
                    self::entry('event_type', 'نوع المناسبة', fn (CleaningBooking $record) => match (self::detail($record, 'event_type')) {
                        'family_dinner' => 'عشاء عائلي', 'birthday' => 'عيد ميلاد', 'large_gathering' => 'تجمع كبير', 'funeral' => 'عزاء', 'other' => 'أخرى', default => null,
                    })->visible(fn (CleaningBooking $record): bool => $record->isEventAssistanceBooking()),
                    self::entry('event_guests', 'عدد الضيوف', fn (CleaningBooking $record) => self::detail($record, 'guest_count'))->visible(fn (CleaningBooking $record): bool => $record->isEventAssistanceBooking()),
                    self::entry('event_service', 'الخدمة المخصصة', fn (CleaningBooking $record) => self::detail($record, 'custom_service'))->visible(fn (CleaningBooking $record): bool => $record->isEventAssistanceBooking()),
                    self::entry('notes', 'ملاحظات الطلب', fn (CleaningBooking $record) => self::detail($record, 'notes'))->columnSpanFull(),
                    self::entry('special_requirement', 'المتطلبات الخاصة', fn (CleaningBooking $record) => self::detail($record, 'special_requirement'))->columnSpanFull(),
                ])->columns(2)->columnSpanFull(),
            Section::make('بيانات العمال والتنفيذ')
                ->schema([
                    self::entry('assigned_worker', 'العامل المعيّن', fn (CleaningBooking $record) => self::workerName($record->worker)),
                    self::entry('preferred_worker', 'العامل المفضل', fn (CleaningBooking $record) => self::workerName($record->preferredWorker)),
                    self::entry('specific_workers', 'العمال الذين اختارهم العميل', self::specificWorkers(...))->listWithLineBreaks()->columnSpanFull(),
                    self::entry('assignments', 'العاملون المرتبطون وحالة كل عامل', self::assignments(...))->listWithLineBreaks()->columnSpanFull(),
                    self::entry('started_travel', 'وقت بدء التوجه', fn (CleaningBooking $record) => self::dateTime($record->started_travel_at)),
                    self::entry('arrived', 'وقت الوصول', fn (CleaningBooking $record) => self::dateTime($record->arrived_at)),
                    self::entry('started', 'وقت بدء العمل', fn (CleaningBooking $record) => self::dateTime($record->work_started_at)),
                    self::entry('finished', 'وقت انتهاء العمل', fn (CleaningBooking $record) => self::dateTime($record->work_finished_at)),
                    self::entry('confirmed', 'وقت تأكيد العميل', fn (CleaningBooking $record) => self::dateTime($record->customer_confirmed_at)),
                    self::entry('cancelled', 'وقت الإلغاء', fn (CleaningBooking $record) => self::dateTime($record->cancelled_at)),
                    self::entry('completion_message', 'ملاحظات العامل عند الإنهاء', fn (CleaningBooking $record) => $record->worker_completion_message)->columnSpanFull(),
                    self::entry('rejection_message', 'سبب رفض العميل للإنهاء', fn (CleaningBooking $record) => $record->customer_completion_rejection_message)->columnSpanFull(),
                    self::entry('cancellation_reason', 'سبب الإلغاء', fn (CleaningBooking $record) => $record->cancellation_reason)->columnSpanFull(),
                ])->columns(2)->columnSpanFull(),
            Section::make('القيم المالية المحفوظة')
                ->description('عرض القيم المخزنة دون إعادة احتساب الأسعار أو تعديلها.')
                ->schema([
                    self::entry('base_price', 'السعر الأساسي (ل.س)', fn (CleaningBooking $record) => $record->base_price),
                    self::entry('addons_total', 'إجمالي الإضافات (ل.س)', fn (CleaningBooking $record) => $record->addons_total),
                    self::entry('travel_fee', 'رسوم التنقل (ل.س)', fn (CleaningBooking $record) => $record->travel_fee),
                    self::entry('admin_margin', 'هامش الإدارة (ل.س)', fn (CleaningBooking $record) => $record->admin_margin_amount),
                    self::entry('extension_fee', 'رسوم التمديد (ل.س)', fn (CleaningBooking $record) => $record->extension_fee_total),
                    self::entry('coupon', 'كود الخصم', fn (CleaningBooking $record) => $record->platform_coupon_code),
                    self::entry('subtotal', 'السعر قبل الخصم (ل.س)', fn (CleaningBooking $record) => $record->subtotal_before_discount),
                    self::entry('discount', 'قيمة الخصم (ل.س)', fn (CleaningBooking $record) => $record->discount_amount),
                    self::entry('cancellation_fee', 'رسوم الإلغاء (ل.س)', fn (CleaningBooking $record) => $record->cancellation_fee),
                    self::entry('total_price', 'السعر الإجمالي (ل.س)', fn (CleaningBooking $record) => $record->total_price),
                    self::entry('pricing_final', 'هل السعر نهائي؟', fn (CleaningBooking $record) => self::yesNo($record->is_pricing_final)),
                ])->columns(2)->columnSpanFull(),
        ];
    }

    private static function entry(string $name, string $label, callable $state): TextEntry
    {
        return TextEntry::make('saved_'.$name)->label($label)
            ->state(fn (?CleaningBooking $record) => $record === null ? null : $state($record))
            ->dehydrated(false)->placeholder('غير مسجل');
    }

    public static function detail(CleaningBooking $record, string ...$keys): ?string
    {
        $details = $record->property_details ?? [];
        foreach ($keys as $key) {
            $value = $details[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function rooms(CleaningBooking $record): array
    {
        if ($record->isEventAssistanceBooking()) {
            return [];
        }

        // Actual stored rooms take precedence over reconstructed legacy room counts.
        $record->loadMissing('rooms.assignedWorker.user');
        $rooms = $record->rooms;
        if ($rooms->isEmpty()) {
            if (array_intersect(['room_size_breakdown', 'bedrooms', 'rooms', 'bathrooms', 'kitchens', 'living_room_size', 'balconies', 'sheds', 'corridors'], array_keys($record->property_details ?? [])) === []) {
                return [];
            }

            return array_map(fn (array $room): string => self::roomLabel($room['room_type'], $room['room_size']), WorkerRoomAssignmentPlanner::generateRoomBlueprints($record->property_details ?? []));
        }

        return $rooms->map(function ($room): string {
            $worker = self::workerName($room->assignedWorker);
            return self::roomLabel($room->room_type, $room->room_size).($worker === null ? '' : ' — '.$worker);
        })->all();
    }

    private static function roomLabel(string $type, string $size): string
    {
        $type = match ($type) {
            'bedroom' => 'غرفة نوم', 'bathroom' => 'حمّام', 'toilet' => 'دورة مياه',
            'kitchen' => 'مطبخ', 'living_room' => 'غرفة معيشة', 'balcony' => 'شرفة',
            'corridor' => 'ممر', 'shed' => 'مستودع', 'room' => 'غرفة', default => $type,
        };
        $size = match ($size) {
            'small' => 'صغيرة', 'medium' => 'متوسطة', 'large' => 'كبيرة', 'very_large' => 'كبيرة جداً', default => $size,
        };

        if (in_array($type, ['مطبخ', 'حمّام', 'ممر', 'مستودع'], true)) {
            $size = match ($size) { 'صغيرة' => 'صغير', 'متوسطة' => 'متوسط', 'كبيرة' => 'كبير', 'كبيرة جداً' => 'كبير جداً', default => $size };
        }

        return trim($type.' '.$size);
    }

    private static function workerName(?Worker $worker): ?string
    {
        return $worker?->user?->name ?: $worker?->first_name;
    }

    private static function specificWorkers(CleaningBooking $record): array
    {
        $ids = $record->specificWorkerIds();
        if ($ids === []) {
            return [];
        }

        $workers = Worker::query()->with('user')->whereIn('id', $ids)->get()->keyBy('id');

        return array_map(fn (int $id): string => self::workerName($workers->get($id)) ?? '#'.$id, $ids);
    }

    private static function assignments(CleaningBooking $record): array
    {
        return $record->workerAssignments->map(function ($assignment): string {
            $status = match (self::enumValue($assignment->status)) {
                'pending' => 'قيد الانتظار', 'accepted' => 'مقبول',
                'accepted_waiting_for_order_start' => 'بانتظار بدء الطلب',
                'awaiting_start_verification' => 'بانتظار التحقق من البدء',
                'start_approved' => 'تمت الموافقة على البدء', 'in_progress' => 'قيد التنفيذ',
                'awaiting_customer_completion' => 'بانتظار تأكيد العميل',
                'time_extension_requested' => 'تم طلب التمديد', 'completed' => 'مكتمل',
                'rejected' => 'مرفوض', 'withdrawn' => 'منسحب', 'cancelled' => 'ملغى',
                default => 'غير مسجل',
            };
            $worker = self::workerName($assignment->worker) ?? '#'.$assignment->worker_id;
            $phone = $assignment->worker?->user?->phone;

            return $worker.' — '.$status.($phone ? ' — '.$phone : '');
        })->all();
    }

    private static function enumValue(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    private static function yesNo(?bool $value): ?string
    {
        return $value === null ? null : ($value ? 'نعم' : 'لا');
    }

    private static function dateTime(mixed $value): ?string
    {
        return $value?->copy()->setTimezone((string) config('app.dashboard_timezone', 'Asia/Damascus'))->format('Y-m-d H:i');
    }
}
