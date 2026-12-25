<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Schemas;

use App\Models\PlatformCoupon;
use BackedEnum;
use Carbon\Carbon;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingRoom;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Services\CleaningBookingFinancialExposureService;
use Modules\Cleaning\Services\CleaningBookingTeamPresentation;
use Modules\Cleaning\Services\CleaningCouponPricingService;
use Modules\Cleaning\Services\CleaningV3AdminBookingDetailsPresenter;
use Modules\Cleaning\Services\CleaningV3DailyBookingProjection;
use Modules\Cleaning\Services\CleaningV3DisplayFormatter;
use Modules\User\Services\UserCleaningOrderEstimationService;
use Throwable;

final class CleaningBookingInfolist
{
    /** @var array<int, PlatformCoupon|null> */
    private static array $platformCouponCache = [];

    /** @var array<int, array<string, float>|null> */
    private static array $couponBreakdownCache = [];

    /** Shared, read-only detail sections. No action authorization lives here. */
    public static function sections(): array
    {
        return [
            'summary' => [
                Section::make('الحجز')
                    ->schema([
                        TextEntry::make('booking_number')->label('رقم الحجز')
                            ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state)),
                        TextEntry::make('status')
                            ->label('الحالة')
                            ->badge()
                            ->formatStateUsing(function ($state, CleaningBooking $record): string {
                                $daily = app(CleaningV3DailyBookingProjection::class)->present($record);
                                return $daily === null ? ($state?->label() ?? '-') : CleaningV3DisplayFormatter::state($daily['state']);
                            }),
                        TextEntry::make('booking_kind')
                            ->label('نوع الحجز')
                            ->state(fn (CleaningBooking $record): string => $record->contract_version === 'v3'
                                && self::v3($record)['property']['cleaning_mode'] !== '—'
                                ? self::v3($record)['property']['cleaning_mode']
                                : $record->dashboardKindLabel())
                            ->badge()
                            ->color(fn ($record): string => $record->dashboardKindColor()),
                        TextEntry::make('v3_admission_state')
                            ->label('حالة الاعتماد التشغيلي')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['admission']['label'])
                            ->badge()
                            ->color(fn (CleaningBooking $record): string => self::v3($record)['admission']['color'])
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                        TextEntry::make('v3_payment_method_summary')
                            ->label('طريقة الدفع')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['payment']['method_label'])
                            ->badge()
                            ->color(fn (CleaningBooking $record): string => self::v3($record)['payment']['method_color'])
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                        TextEntry::make('v3_payment_status_summary')
                            ->label('حالة الدفع')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['payment']['status_label'])
                            ->badge()
                            ->color(fn (CleaningBooking $record): string => self::v3($record)['payment']['status_color'])
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                        TextEntry::make('cancelled_at')
                            ->label('وقت الإلغاء')
                            ->formatStateUsing(fn ($state): string => self::dateTime($state))
                            ->placeholder('-')
                            ->visible(fn ($record): bool => filled($record->cancelled_at)),
                        TextEntry::make('cancelled_by_role')
                            ->label('مصدر الإلغاء')
                            ->badge()
                            ->formatStateUsing(fn ($state): string => self::cancellationSourceLabel($state))
                            ->color(fn ($state): string => self::cancellationSourceColor($state))
                            ->placeholder('-')
                            ->visible(fn ($record): bool => filled($record->cancelled_by_role)),
                        TextEntry::make('cancellation_reason')
                            ->label('سبب الإلغاء')
                            ->placeholder('-')
                            ->visible(fn ($record): bool => filled($record->cancellation_reason))
                            ->columnSpanFull(),
                        TextEntry::make('property_type')
                            ->label('نوع العقار')
                            ->formatStateUsing(fn (?string $state, CleaningBooking $record): string => $record->contract_version === 'v3'
                                && filled(self::v3($record)['property']['label'])
                                ? (string) self::v3($record)['property']['label']
                                : self::propertyTypeLabel($state))
                            ->visible(fn ($record): bool => ! self::isEventAssistance($record)),
                        TextEntry::make('v3_dirtiness_summary')
                            ->label('درجة الاتساخ')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['property']['dirtiness'])
                            ->badge()
                            ->color('warning')
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'
                                && ! self::isEventAssistance($record)
                                && self::v3($record)['property']['has_dirtiness']),
                        TextEntry::make('number_of_workers')
                            ->label('عدد العاملين')
                            ->formatStateUsing(fn ($state): string => self::integer($state)),
                        TextEntry::make('v3_gender_preference')
                            ->label('تفضيل جنس العمال')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['property']['gender_preference'])
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                        TextEntry::make('v3_supervision_summary')
                            ->label('نظام الإشراف')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['property']['supervision'])
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                        TextEntry::make('estimated_sqm')
                            ->label('المساحة التقديرية')
                            ->formatStateUsing(fn ($state, CleaningBooking $record): string => $record->contract_version === 'v3'
                                ? self::v3($record)['property']['measured_area']
                                : self::integer($state))
                            ->visible(fn ($record): bool => ! self::isEventAssistance($record)),
                        TextEntry::make('estimated_hours')
                            ->label('المدة التقديرية')
                            ->formatStateUsing(fn ($state, CleaningBooking $record): string => CleaningV3DisplayFormatter::duration(
                                app(CleaningV3DailyBookingProjection::class)->present($record)['durationMinutes']
                                    ?? (int) round((float) $state * 60)
                            )),
                        TextEntry::make('scheduled_date')
                            ->label('التاريخ')
                            ->formatStateUsing(fn ($state): string => self::date($state)),
                        TextEntry::make('scheduled_time')
                            ->label('وقت المهمة')
                            ->formatStateUsing(fn ($state): string => self::time($state)),
                    ])
                    ->columns(2),
                Section::make('العنوان وموقع الخدمة')
                    ->schema([
                        TextEntry::make('v3_location_name')
                            ->label('اسم الموقع')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['location_name'])
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['location_name'])),
                        TextEntry::make('v3_city')
                            ->label('المدينة')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['city'])
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['city'])),
                        TextEntry::make('v3_neighborhood')
                            ->label('الحي')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['neighborhood'])
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['neighborhood'])),
                        TextEntry::make('v3_street_address')
                            ->label('العنوان')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['street'])
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['street'])),
                        TextEntry::make('v3_building')
                            ->label('البناء')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['building'])
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['building'])),
                        TextEntry::make('v3_floor')
                            ->label('الطابق')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['floor'])
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['floor'])),
                        TextEntry::make('v3_address_mobile')
                            ->label('هاتف الموقع')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['mobile'])
                            ->copyable()
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['mobile'])),
                        TextEntry::make('v3_coordinates')
                            ->label('الموقع على الخريطة')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['coordinates'])
                            ->url(fn (CleaningBooking $record): ?string => self::v3($record)['address']['map_url'], shouldOpenInNewTab: true)
                            ->color('primary')
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['coordinates'])),
                        TextEntry::make('v3_address_details')
                            ->label('تفاصيل العنوان والإرشادات')
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['address']['details'])
                            ->visible(fn (CleaningBooking $record): bool => filled(self::v3($record)['address']['details']))
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (CleaningBooking $record): bool => self::hasAddressInfo($record)),
                Section::make('تفاصيل المناسبة')
                    ->schema([
                        TextEntry::make('property_details.event_type')
                            ->label('نوع المناسبة')
                            ->state(fn (CleaningBooking $record): ?string => data_get($record->property_details, 'event_type')
                                ?? self::v3($record)['event']['label'] ?? null)
                            ->formatStateUsing(fn (?string $state): string => self::eventTypeLabel($state))
                            ->placeholder('-'),
                        TextEntry::make('property_details.guest_count')
                            ->label('عدد الضيوف')
                            ->formatStateUsing(fn ($state): string => self::integer($state))
                            ->placeholder('-'),
                        TextEntry::make('property_details.custom_service')->label('الخدمة المخصصة')->placeholder('-'),
                        TextEntry::make('property_details.hours')
                            ->label('عدد الساعات')
                            ->state(fn (CleaningBooking $record): mixed => data_get($record->property_details, 'hours')
                                ?? self::v3($record)['event']['hours'] ?? $record->estimated_hours)
                            ->formatStateUsing(fn ($state): string => self::integer($state))
                            ->placeholder('-'),
                        TextEntry::make('property_details.special_requirement')->label('متطلب خاص')->placeholder('-'),
                        TextEntry::make('property_details.notes')->label('ملاحظات')->placeholder('-'),
                    ])
                    ->columns(2)
                    ->visible(fn ($record): bool => self::isEventAssistance($record)),
                Section::make('الأطراف')
                    ->schema([
                        TextEntry::make('customer.name')->label('العميل')->placeholder('-'),
                        TextEntry::make('customer.phone')->label('رقم العميل')->placeholder('-')->copyable(),
                        TextEntry::make('worker.first_name')->label('العامل الأساسي')->placeholder('-'),
                        TextEntry::make('preferred_workers')
                            ->label('العاملون المفضلون')
                            ->state(fn ($record): array => self::preferredWorkerNames($record))
                            ->badge()
                            ->color('info')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('excluded_workers')
                            ->label('العاملون المستبعدون')
                            ->state(fn (CleaningBooking $record): array => self::v3($record)['workers']['excluded'])
                            ->badge()
                            ->color('danger')
                            ->placeholder('-')
                            ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'
                                && self::v3($record)['workers']['excluded'] !== [])
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('ملاحظات العميل')
                    ->schema([
                        TextEntry::make('customer_notes')
                            ->hiddenLabel()
                            ->state(fn (CleaningBooking $record): ?string => self::v3($record)['property']['notes'])
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => ! self::isEventAssistance($record)
                        && filled(self::v3($record)['property']['notes'])),
                Section::make('مواصفات العقار والطوابق')
                    ->schema([
                        RepeatableEntry::make('v3_property_specs')
                            ->hiddenLabel()
                            ->state(fn (CleaningBooking $record): array => self::v3($record)['property_specs'])
                            ->schema([
                                TextEntry::make('label')->label('البند')->weight('bold'),
                                TextEntry::make('value')->label('القيمة'),
                            ])
                            ->columns(2),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'
                        && ! self::isEventAssistance($record)
                        && self::v3($record)['property_specs'] !== []),
                Section::make('الغرف والمساحات المطلوبة')
                    ->schema([
                        RepeatableEntry::make('v3_rooms')
                            ->hiddenLabel()
                            ->state(fn (CleaningBooking $record): array => self::v3($record)['rooms'])
                            ->schema([
                                TextEntry::make('visit')
                                    ->label('الزيارة')
                                    ->visible(fn ($state): bool => filled($state)),
                                TextEntry::make('name')->label('الغرفة')->weight('bold'),
                                TextEntry::make('quantity')->label('العدد / الكمية'),
                                TextEntry::make('size_or_area')->label('الحجم / المساحة'),
                                TextEntry::make('cleaning_mode')->label('نوع التنظيف')->badge()->color('info'),
                                TextEntry::make('dirtiness')->label('درجة الاتساخ')->badge()->color('warning'),
                                TextEntry::make('scopes')->label('نطاق التنظيف'),
                                TextEntry::make('effort')->label('المدة المقدرة'),
                                TextEntry::make('price')->label('السعر')->weight('bold'),
                            ])
                            ->columns(['default' => 1, 'md' => 3, 'xl' => 4]),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'
                        && ! self::isEventAssistance($record)
                        && self::v3($record)['rooms'] !== []),
                Section::make('الخدمات الإضافية والمواد والمعدات المطلوبة')
                    ->schema([
                        RepeatableEntry::make('v3_services')
                            ->hiddenLabel()
                            ->state(fn (CleaningBooking $record): array => self::v3($record)['services'])
                            ->schema([
                                TextEntry::make('visit')
                                    ->label('الزيارة')
                                    ->visible(fn ($state): bool => filled($state)),
                                TextEntry::make('category')->label('التصنيف')->badge()->color('gray'),
                                TextEntry::make('name')->label('البند')->weight('bold'),
                                TextEntry::make('quantity')->label('الكمية'),
                                TextEntry::make('cleaning_mode')->label('نوع التنظيف'),
                                TextEntry::make('scopes')->label('النطاق'),
                                TextEntry::make('price')->label('السعر')->weight('bold'),
                            ])
                            ->columns(['default' => 1, 'md' => 3, 'xl' => 4]),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'
                        && self::v3($record)['services'] !== []),
                Section::make('جدول الزيارات المجدولة')
                    ->schema([
                        RepeatableEntry::make('v3_visits_schedule')
                            ->hiddenLabel()
                            ->state(fn (CleaningBooking $record): array => self::v3($record)['visits'])
                            ->schema([
                                TextEntry::make('sequence')->label('الزيارة')->weight('bold'),
                                TextEntry::make('date')->label('التاريخ'),
                                TextEntry::make('time')->label('الوقت'),
                                TextEntry::make('duration')->label('المدة المقدرة'),
                                TextEntry::make('workers')->label('عدد العمال'),
                                TextEntry::make('supervision')->label('الإشراف'),
                                TextEntry::make('status')->label('الحالة')->badge()->color('info'),
                                TextEntry::make('total')->label('المبلغ')->weight('bold'),
                            ])
                            ->columns(['default' => 1, 'md' => 2, 'xl' => 4]),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'
                        && self::v3($record)['visits'] !== []),
                Section::make('ملخص السعر والدفع')
                    ->schema([
                        TextEntry::make('summary_v3_base')
                            ->label('قيمة الخدمة الأساسية')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['base']),
                        TextEntry::make('summary_v3_special_services')
                            ->label('الخدمات الإضافية')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['special_services'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_special_services']),
                        TextEntry::make('summary_v3_materials')
                            ->label('مواد التنظيف')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['materials'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_materials']),
                        TextEntry::make('summary_v3_equipment')
                            ->label('أجور المعدات')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['equipment'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_equipment']),
                        TextEntry::make('summary_v3_supervisor')
                            ->label('رسوم الإشراف')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['supervisor'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_supervisor']),
                        TextEntry::make('summary_v3_minimum_top_up')
                            ->label('تكملة الحد الأدنى للطلب')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['minimum_top_up'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_minimum_top_up']),
                        TextEntry::make('summary_v3_additional_worker_fee')
                            ->label('رسوم العمال الإضافيين')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['additional_worker_fee'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_additional_worker_fee']),
                        TextEntry::make('summary_v3_travel')
                            ->label('بدل المواصلات')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['travel']),
                        TextEntry::make('summary_v3_coupon')
                            ->label('خصم الكوبون')
                            ->state(fn (CleaningBooking $record): string => trim(
                                (self::v3($record)['pricing']['coupon_code'] ? self::v3($record)['pricing']['coupon_code'].' — ' : '')
                                .self::v3($record)['pricing']['discount']
                            ))
                            ->color('success')
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_discount']),
                        TextEntry::make('summary_v3_total')
                            ->label('المبلغ الإجمالي')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['total'])
                            ->weight('bold')
                            ->color('primary'),
                    ])
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                Section::make('الغرف المطلوبة')
                    ->schema([
                        RepeatableEntry::make('rooms')
                            ->label('الغرف')
                            ->schema([
                                TextEntry::make('display_label')
                                    ->label('اسم الغرفة')
                                    ->state(fn (CleaningBookingRoom $record): string => self::arabicRoomName($record))
                                    ->placeholder('-')
                                    ->weight('bold'),
                                TextEntry::make('room_size')
                                    ->label('حجم الغرفة')
                                    ->formatStateUsing(static fn ($state): string => match ((string) $state) {
                                        'small' => 'صغيرة',
                                        'medium' => 'متوسطة',
                                        'large' => 'كبيرة',
                                        default => 'غير محدد',
                                    }),
                            ])
                            ->columns(2),
                    ])
                    ->visible(fn ($record): bool => $record->contract_version !== 'v3' && ! self::isEventAssistance($record) && $record->rooms()->exists()),
            ],
            'execution' => [
                Section::make('أوقات التنفيذ')
                    ->schema([
                        TextEntry::make('work_started_at')->label('بدأ العمل')->formatStateUsing(fn ($state): string => self::dateTime($state))->placeholder('-'),
                        TextEntry::make('work_finished_at')->label('انتهى العمل')->formatStateUsing(fn ($state): string => self::dateTime($state))->placeholder('-'),
                        TextEntry::make('customer_confirmed_at')->label('تأكيد العميل')->formatStateUsing(fn ($state): string => self::dateTime($state))->placeholder('-'),
                    ])
                    ->columns(3),
                Section::make('الفريق')
                    ->schema([
                        TextEntry::make('worker_acceptance')
                            ->label('قبول العاملين')
                            ->state(static function (CleaningBooking $record): string {
                                $team = app(CleaningBookingTeamPresentation::class)->counts($record);
                                return sprintf('%d / %d', $team['accepted'], $team['required']);
                            }),
                        TextEntry::make('remaining_workers')
                            ->label('العاملون المتبقون')
                            ->state(fn (CleaningBooking $record): string => self::integer(app(CleaningBookingTeamPresentation::class)->counts($record)['remaining'])),
                        TextEntry::make('active_supervisor')
                            ->label('مشرف الطلب')
                            ->state(static function (CleaningBooking $record): string {
                                $active = $record->supervisorAssignments()
                                    ->whereNull('released_at')
                                    ->with('supervisor')
                                    ->latest('assigned_at')
                                    ->first();

                                return $active?->supervisor?->name ?: 'لم يتم تعيين مشرف لهذا الطلب';
                            })
                            ->badge()
                            ->color(static fn (CleaningBooking $record): string => $record->supervisorAssignments()
                                ->whereNull('released_at')->exists() ? 'info' : 'warning')
                            ->visible(static fn (CleaningBooking $record): bool => $record->isSupervisedTeam() || (int) $record->number_of_workers > 1),
                        TextEntry::make('material_kit_status')
                            ->label('تسليم مواد التنظيف')
                            ->state(static fn (CleaningBooking $record): string => match (app(\Modules\Cleaning\Services\CleaningV3MaterialPreparation::class)->displayStatus($record)) {
                                'preparing' => 'قيد التجهيز',
                                'ready' => 'جاهزة للتسليم',
                                'received' => 'تم التسليم',
                                'not_required' => 'المواد متوفرة لدى العميل',
                                default => 'تعذّر التحقق من حالة المواد',
                            })
                            ->badge()
                            ->color(static fn (CleaningBooking $record): string => match ($record->materialKit?->status) {
                                'received' => 'success',
                                'ready' => 'info',
                                default => 'warning',
                            }),
                    ])
                    ->columns(3),
            ],
            'finance' => [
                Section::make(__('cleaning_admin.booking_workspace.detail_finance'))
                    ->description(__('cleaning_admin.booking_workspace.amount_explanation'))
                    ->schema([
                        TextEntry::make('customer_payment_method')
                            ->label('طريقة الدفع')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['payment']['method_label'])
                            ->badge()
                            ->color(fn (CleaningBooking $record): string => self::v3($record)['payment']['method_color']),
                        TextEntry::make('customer_collection_status')
                            ->label('حالة دفع العميل')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['payment']['status_label'])
                            ->badge()
                            ->color(fn (CleaningBooking $record): string => self::v3($record)['payment']['status_color']),
                        TextEntry::make('v3_finance_base')
                            ->label('قيمة الخدمة الأساسية')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['base']),
                        TextEntry::make('v3_finance_special_services')
                            ->label('الخدمات الإضافية')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['special_services'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_special_services']),
                        TextEntry::make('v3_finance_materials')
                            ->label('مواد التنظيف')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['materials'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_materials']),
                        TextEntry::make('v3_finance_equipment')
                            ->label('أجور المعدات')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['equipment'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_equipment']),
                        TextEntry::make('v3_finance_supervisor')
                            ->label('رسوم الإشراف')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['supervisor'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_supervisor']),
                        TextEntry::make('v3_finance_minimum_top_up')
                            ->label('تكملة الحد الأدنى للطلب')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['minimum_top_up'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_minimum_top_up']),
                        TextEntry::make('v3_finance_additional_worker_fee')
                            ->label('رسوم العمال الإضافيين')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['additional_worker_fee'])
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_additional_worker_fee']),
                        TextEntry::make('v3_finance_travel')
                            ->label('بدل المواصلات')
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['travel']),
                        TextEntry::make('v3_finance_discount')
                            ->label('خصم الكوبون')
                            ->state(fn (CleaningBooking $record): string => trim(
                                (self::v3($record)['pricing']['coupon_code'] ? self::v3($record)['pricing']['coupon_code'].' — ' : '')
                                .self::v3($record)['pricing']['discount']
                            ))
                            ->color('success')
                            ->visible(fn (CleaningBooking $record): bool => self::v3($record)['pricing']['has_discount']),
                        TextEntry::make('recorded_v3_booking_amount')
                            ->label(__('cleaning_admin.booking_workspace.amount'))
                            ->state(fn (CleaningBooking $record): string => self::v3($record)['pricing']['total'])
                            ->weight('bold'),
                        TextEntry::make('recorded_v3_worker_amount')
                            ->label(__('cleaning_admin.booking_workspace.assignment_amount'))
                            ->state(fn (CleaningBooking $record): string => CleaningV3DisplayFormatter::money(
                                app(CleaningBookingFinancialExposureService::class)->v3AssignmentAmounts($record)['total'] ?? null
                            )),
                    ])
                    ->columns(2)
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                Section::make(__('cleaning_admin.booking_workspace.assignment_amount'))
                    ->description(__('cleaning_admin.booking_workspace.assignment_explanation'))
                    ->schema([
                        RepeatableEntry::make('v3_recorded_assignments')
                            ->hiddenLabel()
                            ->state(fn (CleaningBooking $record): array => app(CleaningBookingFinancialExposureService::class)->v3AssignmentAmounts($record)['assignments'] ?? [])
                            ->schema([
                                TextEntry::make('worker')->label(__('cleaning_admin.booking_workspace.worker'))->placeholder('—'),
                                TextEntry::make('status')->label(__('cleaning_admin.booking_workspace.status'))->formatStateUsing(fn ($state): string => self::workerAssignmentStatusLabel($state)),
                                TextEntry::make('amount')->label(__('cleaning_admin.booking_workspace.amount'))->formatStateUsing(fn ($state): string => CleaningV3DisplayFormatter::money($state))->placeholder('—'),
                            ])
                            ->columns(3),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version === 'v3'),
                Section::make('الملخص المالي لهذا الطلب')
                    ->description('قيم مسجلة في الخادم لهذا الطلب وحده؛ المبالغ التقديرية ليست إثباتاً للدفع ولا تُجمع مع طلبات أخرى.')
                    ->schema([
                        TextEntry::make('financial_reconciliation_alert')
                            ->label('تحذير التسوية المالية')
                            ->state(static function (CleaningBooking $record): string {
                                $exposure = app(CleaningBookingFinancialExposureService::class)->forBooking($record);

                                return $exposure === null ? '' : sprintf(
                                    'فرق غير مموّل: %s ل.س — مستحق العامل: %s، هامش الإدارة: %s، إجمالي العميل: %s. يحتاج مراجعة قبل التسوية.',
                                    number_format($exposure['gap'], 2),
                                    number_format($exposure['workerPayable'], 2),
                                    number_format($exposure['adminMargin'], 2),
                                    number_format($exposure['customerTotal'], 2),
                                ).($exposure['supervisorFee'] > 0
                                    ? sprintf(' رسوم الإشراف المحجوزة ضمن الطلب: %s ل.س.', number_format($exposure['supervisorFee'], 2))
                                    : '');
                            })
                            ->visible(static fn (CleaningBooking $record): bool =>
                                (app(CleaningBookingFinancialExposureService::class)->forBooking($record)['gap'] ?? 0) > 0)
                            ->color('danger')
                            ->badge()
                            ->columnSpanFull(),
                        TextEntry::make('financial_service')
                            ->label('قيمة الخدمة')
                            ->state(fn (CleaningBooking $record): string => self::financialServiceSummary($record)),
                        TextEntry::make('supervisor_billable_time')
                            ->label('وقت الإشراف المحتسب')
                            ->state(static fn (CleaningBooking $record): string => sprintf(
                                '%s ساعة',
                                number_format((float) data_get($record->property_details, '_supervisor_pricing.hours', 0), 2),
                            ))
                            ->visible(static fn (CleaningBooking $record): bool => (int) data_get($record->property_details, '_supervisor_pricing.billableMinutes', 0) > 0),
                        TextEntry::make('supervisor_price')
                            ->label('أجرة المشرف بالساعة')
                            ->state(static fn (CleaningBooking $record): string => self::money(
                                data_get($record->property_details, '_supervisor_pricing.hourlyRate', 0),
                            ))
                            ->visible(static fn (CleaningBooking $record): bool => (int) data_get($record->property_details, '_supervisor_pricing.billableMinutes', 0) > 0),
                        TextEntry::make('supervisor_charge')
                            ->label('رسوم الإشراف المحتسبة ضمن خدمة العميل (ليست مستحق المشرف)')
                            ->state(static fn (CleaningBooking $record): string => self::money(
                                data_get($record->property_details, '_supervisor_pricing.fee', 0),
                            ))
                            ->visible(static fn (CleaningBooking $record): bool => (int) data_get($record->property_details, '_supervisor_pricing.billableMinutes', 0) > 0),
                        TextEntry::make('supervisor_fee_difference')
                            ->label('فرق رسوم الإشراف عن مستحق المشرف (للمراجعة المحاسبية)')
                            ->state(static fn (CleaningBooking $record): string => self::money(
                                max(0.0,
                                    (float) data_get($record->property_details, '_supervisor_pricing.fee', 0)
                                    - (float) data_get($record->property_details, '_supervisor_pricing.compensationAmount', 0)
                                )
                            ))
                            ->visible(static fn (CleaningBooking $record): bool => (int) data_get($record->property_details, '_supervisor_pricing.billableMinutes', 0) > 0),
                        TextEntry::make('supervisor_compensation_unconfirmed')
                            ->label('مستحق المشرف — مخصص مقابل مصروف')
                            ->state(static function (CleaningBooking $record): string {
                                $payable = DB::table('cleaning_supervisor_compensation_payables')
                                    ->where('cleaning_booking_id', $record->id)->first();
                                if ($payable !== null) {
                                    return self::money($payable->amount).' — '.match ((string) $payable->status) {
                                        'accrued' => 'مستحق مثبت، لم يُثبت الصرف النقدي بعد',
                                        'paid' => 'مسدد في السجل المالي',
                                        default => 'حالة مالية تتطلب المراجعة',
                                    };
                                }

                                $planned = (float) data_get($record->property_details, '_supervisor_pricing.compensationAmount', 0);
                                return self::money($planned).' — متوقع وفق التسعير؛ لم ينشأ قيد استحقاق نهائي بعد';
                            })
                            ->visible(static fn (CleaningBooking $record): bool => (int) $record->number_of_workers > 1)
                            ->columnSpanFull(),
                        TextEntry::make('financial_travel')
                            ->label('رسوم التنقل')
                            ->state(fn (CleaningBooking $record): string => self::money($record->travel_fee))
                            ->visible(fn (CleaningBooking $record): bool => (float) ($record->travel_fee ?? 0) > 0),
                        TextEntry::make('financial_admin')
                            ->label('هامش الإدارة')
                            ->state(fn (CleaningBooking $record): string => self::financialAdminSummary($record)),
                        TextEntry::make('coupon_applied')
                            ->label('تم تطبيق كوبون؟')
                            ->state(fn (CleaningBooking $record): string => self::couponUsed($record) ? 'نعم' : 'لا')
                            ->badge()
                            ->color(fn (CleaningBooking $record): string => self::couponUsed($record) ? 'success' : 'gray'),
                        TextEntry::make('coupon_discount_value')
                            ->label('قيمة خصم الكوبون')
                            ->state(fn (CleaningBooking $record): string => self::money(self::couponDiscountAmount($record)))
                            ->visible(fn (CleaningBooking $record): bool => self::couponUsed($record)),
                        TextEntry::make('financial_coupon')
                            ->label('تفاصيل الكوبون')
                            ->state(fn (CleaningBooking $record): string => self::financialCouponSummary($record))
                            ->visible(fn (CleaningBooking $record): bool => self::couponUsed($record)),
                        TextEntry::make('financial_before_coupon')
                            ->label('قبل الكوبون')
                            ->state(fn (CleaningBooking $record): string => self::money(self::priceBeforeCoupon($record)))
                            ->visible(fn (CleaningBooking $record): bool => self::couponUsed($record)),
                        TextEntry::make('financial_customer_total')
                            ->label('المطلوب من العميل')
                            ->state(fn (CleaningBooking $record): string => self::money(
                                self::couponUsed($record)
                                    ? (self::couponBreakdown($record)['totalPrice'] ?? $record->total_price)
                                    : $record->total_price
                            ))
                            ->weight('bold'),
                    ])
                    ->columns(2)
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version !== 'v3'),
                Section::make('مستحقات العمال لهذا الطلب')
                    ->description('القيم الحالية من الخادم، وتتغير وفق الحضور والتسوية؛ لا تصبح نهائية إلا بعد إغلاق الطلب مالياً.')
                    ->schema([
                        RepeatableEntry::make('acceptedWorkerAssignments')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('worker.user.name')
                                    ->label('العامل')
                                    ->placeholder('-')
                                    ->weight('bold'),
                                TextEntry::make('worker_amount')
                                    ->label('الإجمالي قبل هامش الإدارة')
                                    ->state(fn (CleaningBookingWorkerAssignment $record): string => self::finalWorkerAmount($record))
                                    ->weight('bold')
                                    ->color('info'),
                                TextEntry::make('admin_margin_amount')
                                    ->label('هامش الإدارة المقتطع')
                                    ->state(fn (CleaningBookingWorkerAssignment $record): string => self::money($record->admin_margin_amount)),
                                TextEntry::make('net_worker_amount')
                                    ->label('صافي مستحق العامل (بعد الهامش، يشمل التنقل)')
                                    ->state(fn (CleaningBookingWorkerAssignment $record): string => self::money(max(0.0,
                                        (float) ($record->worker_amount ?? ((float) $record->service_share_amount + (float) $record->travel_fee))
                                        - (float) $record->admin_margin_amount,
                                    )))
                                    ->weight('bold')
                                    ->color('success'),
                                TextEntry::make('status')
                                    ->label('حالة العامل')
                                    ->badge()
                                    ->formatStateUsing(fn ($state): string => self::workerAssignmentStatusLabel($state))
                                    ->color(fn ($state): string => self::workerAssignmentStatusColor($state)),
                            ])
                            ->columns(4),
                    ])
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version !== 'v3' && $record->acceptedWorkerAssignments()->exists()),
            ],
            'exceptions' => [
                Section::make('النزاعات')
                    ->schema([
                        TextEntry::make('disputes_count')->counts('disputes')->label('عدد النزاعات'),
                    ])
                    ->visible(fn ($record): bool => $record->disputes()->exists()),
            ],
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema->components(array_merge(...array_values(self::sections())));
    }

    private static function couponUsed(CleaningBooking $record): bool
    {
        return filled($record->platform_coupon_code)
            || $record->platform_coupon_id !== null
            || (float) ($record->discount_amount ?? 0) > 0;
    }

    private static function couponCode(CleaningBooking $record): string
    {
        return (string) ($record->platform_coupon_code ?: self::platformCoupon($record)?->code ?: '—');
    }

    private static function couponValueLabel(CleaningBooking $record): string
    {
        $coupon = self::platformCoupon($record);
        if ($coupon === null || $coupon->discount_value === null) {
            return '—';
        }

        $value = (float) $coupon->discount_value;
        if ($coupon->discount_type === 'percentage') {
            return self::decimal($value).'%';
        }

        return self::money($value);
    }

    private static function financialServiceSummary(CleaningBooking $record): string
    {
        $breakdown = self::couponBreakdown($record);
        $gross = (float) ($breakdown['grossServiceAmount']
            ?? ((float) ($record->base_price ?? 0) + (float) ($record->addons_total ?? 0)));
        $net = (float) ($breakdown['serviceAmount'] ?? $gross);

        if (abs($gross - $net) <= 0.01) {
            return self::money($net);
        }

        return sprintf('%s (قبل الخصم %s)', self::money($net), self::money($gross));
    }

    private static function financialAdminSummary(CleaningBooking $record): string
    {
        if (! self::couponUsed($record)) {
            return self::money($record->admin_margin_amount);
        }

        $breakdown = self::couponBreakdown($record);
        $gross = (float) ($breakdown['grossAdminMargin'] ?? $record->admin_margin_amount ?? 0);
        $net = (float) ($breakdown['adminMargin'] ?? $record->admin_margin_amount ?? 0);

        return sprintf('%s (قبل الخصم %s)', self::money($net), self::money($gross));
    }

    private static function financialCouponSummary(CleaningBooking $record): string
    {
        $value = self::couponValueLabel($record);
        $discount = (float) (self::couponBreakdown($record)['discountAmount']
            ?? $record->discount_amount
            ?? 0);

        return sprintf('%s • %s • خصم %s', self::couponCode($record), $value, self::money($discount));
    }

    private static function couponDiscountAmount(CleaningBooking $record): float
    {
        return max(0.0, (float) (
            self::couponBreakdown($record)['discountAmount']
            ?? $record->discount_amount
            ?? 0
        ));
    }

    private static function priceBeforeCoupon(CleaningBooking $record): float
    {
        if ($record->subtotal_before_discount !== null) {
            return max(0.0, (float) $record->subtotal_before_discount);
        }

        return max(0.0, (float) ($record->total_price ?? 0) + (float) ($record->discount_amount ?? 0));
    }

    /** @return array<string, float>|null */
    private static function couponBreakdown(CleaningBooking $record): ?array
    {
        $bookingId = (int) $record->getKey();

        if (! array_key_exists($bookingId, self::$couponBreakdownCache)) {
            self::$couponBreakdownCache[$bookingId] = app(CleaningCouponPricingService::class)
                ->storedBreakdown($record);
        }

        return self::$couponBreakdownCache[$bookingId];
    }

    private static function platformCoupon(CleaningBooking $record): ?PlatformCoupon
    {
        $couponId = (int) ($record->platform_coupon_id ?? 0);
        if ($couponId <= 0) {
            return null;
        }

        if (! array_key_exists($couponId, self::$platformCouponCache)) {
            self::$platformCouponCache[$couponId] = PlatformCoupon::query()->find($couponId);
        }

        return self::$platformCouponCache[$couponId];
    }

    private static function preferredWorkerNames(mixed $record): array
    {
        if ($record instanceof CleaningBooking && $record->contract_version === 'v3') {
            return self::v3($record)['workers']['preferred'];
        }

        $names = collect();

        if ($record->preferredWorker !== null) {
            $names->push($record->preferredWorker->first_name ?: $record->preferredWorker->user?->name);
        }

        $workerIds = $record->specificWorkerIds();
        if ($workerIds !== []) {
            foreach (\App\Models\Worker::query()->with('user')->whereIn('id', $workerIds)->get() as $worker) {
                $names->push($worker->first_name ?: $worker->user?->name);
            }
        }

        return $names
            ->filter(fn ($name): bool => filled($name))
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private static function v3(CleaningBooking $record): array
    {
        return app(CleaningV3AdminBookingDetailsPresenter::class)->present($record);
    }

    private static function hasAddressInfo(CleaningBooking $record): bool
    {
        $address = self::v3($record)['address'];

        return filled($address['location_name'])
            || filled($address['city'])
            || filled($address['neighborhood'])
            || filled($address['street'])
            || filled($address['building'])
            || filled($address['floor'])
            || filled($address['details'])
            || filled($address['coordinates']);
    }

    private static function isEventAssistance(mixed $record): bool
    {
        if ($record === null) {
            return false;
        }

        if ($record instanceof CleaningBooking) {
            return $record->isEventAssistanceBooking();
        }

        return $record->property_type === UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE;
    }

    private static function workerAssignmentStatusLabel(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : $state;

        return match ((string) $value) {
            'pending' => 'قيد الانتظار',
            'accepted' => 'مقبول',
            'accepted_waiting_for_order_start' => 'مقبول وبانتظار بدء الطلب',
            'awaiting_start_verification' => 'بانتظار التحقق من البدء',
            'start_approved' => 'تمت الموافقة على البدء',
            'in_progress' => 'قيد التنفيذ',
            'awaiting_customer_completion' => 'بانتظار تأكيد العميل',
            'time_extension_requested' => 'تم طلب تمديد الوقت',
            'completed' => 'مكتمل',
            'rejected' => 'مرفوض',
            'withdrawn' => 'منسحب',
            'cancelled' => 'ملغى',
            default => '-',
        };
    }

    private static function workerAssignmentStatusColor(mixed $state): string
    {
        $value = $state?->value ?? $state;

        return match ((string) $value) {
            'completed' => 'success',
            'rejected', 'cancelled' => 'danger',
            'withdrawn' => 'warning',
            'in_progress', 'time_extension_requested' => 'primary',
            'accepted', 'accepted_waiting_for_order_start', 'awaiting_start_verification', 'start_approved', 'awaiting_customer_completion' => 'info',
            default => 'gray',
        };
    }

    private static function propertyTypeLabel(?string $value): string
    {
        return match ($value) {
            'apartment' => 'شقة',
            'villa' => 'فيلا',
            'house' => 'منزل',
            'office' => 'مكتب',
            'studio' => 'استوديو',
            'event_assistance' => 'مساعدة مناسبة',
            'hourly_worker' => 'عامل بالساعة (مدة ثابتة)',
            null, '' => '-',
            default => $value,
        };
    }

    private static function eventTypeLabel(?string $value): string
    {
        return match ($value) {
            'family_dinner' => 'عشاء عائلي',
            'birthday' => 'عيد ميلاد',
            'large_gathering' => 'تجمع كبير',
            'funeral' => 'عزاء',
            'other' => 'أخرى',
            null, '' => '-',
            default => $value,
        };
    }

    private static function finalWorkerAmount(CleaningBookingWorkerAssignment $assignment): string
    {
        $amount = $assignment->worker_amount;

        if ($amount === null) {
            $amount = (float) ($assignment->service_share_amount ?? 0)
                + (float) ($assignment->travel_fee ?? 0);
        }

        return self::money($amount);
    }

    private static function arabicRoomName(CleaningBookingRoom $room): string
    {
        $type = match ((string) $room->room_type) {
            'bedroom' => 'غرفة نوم',
            'bathroom' => 'حمّام',
            'toilet' => 'دورة مياه',
            'kitchen' => 'مطبخ',
            'living_room' => 'غرفة معيشة',
            'balcony' => 'شرفة',
            'corridor' => 'ممر',
            'shed' => 'سقيفة',
            default => 'غرفة',
        };

        $size = match ((string) $room->room_size) {
            'small' => 'صغيرة',
            'medium' => 'متوسطة',
            'large' => 'كبيرة',
            default => null,
        };

        return $size !== null ? $type.' '.$size : $type;
    }

    private static function roomTypeLabel(?string $value): string
    {
        return match ($value) {
            'bedroom' => 'غرفة نوم',
            'bathroom' => 'حمام',
            'toilet' => 'دورة مياه',
            'kitchen' => 'مطبخ',
            'living_room' => 'غرفة معيشة',
            'balcony' => 'شرفة',
            'corridor' => 'ممر',
            'shed' => 'سقيفة',
            'room' => 'غرفة',
            null, '' => '-',
            default => $value,
        };
    }

    private static function roomSizeLabel(?string $value): string
    {
        return match ($value) {
            'small' => 'صغير',
            'medium' => 'متوسط',
            'large' => 'كبير',
            null, '' => '-',
            default => $value,
        };
    }

    private static function roomAssignmentSourceLabel(mixed $state): string
    {
        $value = $state?->value ?? $state;

        return match ((string) $value) {
            'customer' => 'العميل',
            'worker' => 'العامل',
            'auto' => 'تلقائي',
            'admin' => 'الإدارة',
            default => '-',
        };
    }

    private static function cancellationSourceLabel(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : $state;

        return match ((string) $value) {
            'customer' => 'ألغاه العميل',
            'worker' => 'ألغاه العامل',
            default => '-',
        };
    }

    private static function cancellationSourceColor(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : $state;

        return match ((string) $value) {
            'customer' => 'danger',
            'worker' => 'warning',
            default => 'gray',
        };
    }

    private static function money(mixed $amount): string
    {
        return self::integer($amount).' ل.س';
    }

    private static function decimal(float $value): string
    {
        return mb_rtrim(mb_rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }

    private static function integer(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        return number_format((int) round((float) $value), 0, '.', ',');
    }

    private static function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            return (string) $value;
        }
    }

    private static function time(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            return Carbon::parse((string) $value)->format('h:i A');
        } catch (Throwable) {
            return (string) $value;
        }
    }

    private static function dateTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            return Carbon::parse($value)->format('Y-m-d h:i A');
        } catch (Throwable) {
            return (string) $value;
        }
    }
}
