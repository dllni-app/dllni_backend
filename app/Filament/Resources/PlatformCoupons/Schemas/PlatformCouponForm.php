<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlatformCoupons\Schemas;

use App\Models\PlatformCoupon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class PlatformCouponForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('بيانات الكوبون')
                ->columns(2)
                ->schema([
                    TextInput::make('code')->label('الرمز')->required()->maxLength(50)->unique(ignoreRecord: true)
                        ->helperText('يقترح النظام رمزًا معبرًا وغير مكرر تلقائيًا، ويمكنك تعديله يدويًا.')
                        ->suffixAction(
                            Action::make('suggestCouponCode')
                                ->label('اقتراح رمز')
                                ->icon('heroicon-o-arrow-path')
                                ->tooltip('اقتراح رمز جديد')
                                ->disabled(fn (Get $get): bool => ! self::canGenerateCouponCode($get))
                                ->action(function (Get $get, Set $set): void {
                                    $set('code', self::generateCouponCode($get));
                                }),
                        )
                        ->dehydrateStateUsing(fn (?string $state): string => mb_strtoupper(mb_trim((string) $state))),
                    Select::make('section')->label('القسم')->required()->native(false)->live()->options([
                        PlatformCoupon::SECTION_CLEANING => 'التنظيف',
                        PlatformCoupon::SECTION_RESTAURANT => 'المطاعم',
                        PlatformCoupon::SECTION_SUPERMARKET => 'السوبر ماركت',
                        PlatformCoupon::SECTION_ALL => 'جميع الأقسام',
                    ]),
                    TextInput::make('title_ar')->label('العنوان')->required()->maxLength(255),
                    Textarea::make('description_ar')->label('الوصف')->required()->rows(3)->columnSpanFull(),
                ]),
            Section::make('قيمة الخصم')
                ->columns(2)
                ->schema([
                    Select::make('discount_type')->label('نوع الخصم')->required()->native(false)->live()->options([
                        PlatformCoupon::DISCOUNT_FIXED => 'مبلغ ثابت',
                        PlatformCoupon::DISCOUNT_PERCENTAGE => 'نسبة مئوية',
                    ]),
                    TextInput::make('discount_value')->label('قيمة الخصم')->required()->numeric()->minValue(0.01)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            if (filled($get('code')) || ! self::canGenerateCouponCode($get)) {
                                return;
                            }

                            $set('code', self::generateCouponCode($get));
                        })
                        ->maxValue(fn (Get $get): ?int => $get('discount_type') === PlatformCoupon::DISCOUNT_PERCENTAGE ? 100 : null),
                    TextInput::make('max_discount_amount')->label('الحد الأقصى للخصم')->numeric()->minValue(0)
                        ->visible(fn (Get $get): bool => $get('discount_type') === PlatformCoupon::DISCOUNT_PERCENTAGE),
                    TextInput::make('min_order_amount')->label('الحد الأدنى للطلب')->numeric()->minValue(0),
                ]),
            Section::make('تمويل الخصم')
                ->description('يطبق هذا التمويل على طلبات المطاعم والسوبرماركت فقط. تنظيفات تستمر بمنطق هامش الإدارة الحالي. الافتراضي: المنصة تتحمل كامل الخصم.')
                ->columns(2)
                ->visible(fn (Get $get): bool => in_array($get('section'), [
                    PlatformCoupon::SECTION_RESTAURANT,
                    PlatformCoupon::SECTION_SUPERMARKET,
                    PlatformCoupon::SECTION_ALL,
                ], true))
                ->schema([
                    Select::make('funding_type')
                        ->label('مصدر تمويل الخصم')
                        ->required()
                        ->native(false)
                        ->live()
                        ->default(PlatformCoupon::FUNDING_PLATFORM)
                        ->options([
                            PlatformCoupon::FUNDING_PLATFORM => 'المنصة 100%',
                            PlatformCoupon::FUNDING_SHARED => 'مشترك بين المنصة وصاحب العمل',
                            PlatformCoupon::FUNDING_MERCHANT => 'صاحب العمل 100%',
                        ]),
                    TextInput::make('platform_funding_percent')
                        ->label('نسبة تحمل المنصة')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->suffix('%')
                        ->default(100)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, mixed $state): void {
                            $platform = max(0.0, min(100.0, (float) $state));
                            $set('merchant_funding_percent', round(100 - $platform, 2));
                        })
                        ->visible(fn (Get $get): bool => $get('funding_type') === PlatformCoupon::FUNDING_SHARED),
                    TextInput::make('merchant_funding_percent')
                        ->label('نسبة تحمل صاحب العمل')
                        ->numeric()
                        ->suffix('%')
                        ->default(0)
                        ->disabled()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => $get('funding_type') === PlatformCoupon::FUNDING_SHARED),
                    TextInput::make('max_platform_funding_amount')
                        ->label('الحد الأقصى الذي تتحمله المنصة من الطلب')
                        ->numeric()
                        ->minValue(0)
                        ->helperText('اختياري. إذا كان أقل من حصة المنصة، يتحمل صاحب العمل الفرق.')
                        ->visible(fn (Get $get): bool => $get('funding_type') !== PlatformCoupon::FUNDING_MERCHANT),
                    Toggle::make('cap_platform_funding_to_revenue')
                        ->label('لا تسمح أن تتجاوز حصة المنصة إيرادها من الطلب')
                        ->helperText('عند التفعيل، ينتقل الجزء الزائد من الخصم إلى صاحب العمل ويظهر ذلك بوضوح في الـ snapshot.')
                        ->default(false)
                        ->visible(fn (Get $get): bool => $get('funding_type') !== PlatformCoupon::FUNDING_MERCHANT),
                ]),
            Section::make('المستخدمون والحدود')
                ->columns(2)
                ->schema([
                    Select::make('audience_type')->label('المستفيدون')->required()->native(false)->live()->default(PlatformCoupon::AUDIENCE_ALL_USERS)->options([
                        PlatformCoupon::AUDIENCE_ALL_USERS => 'جميع المستخدمين',
                        PlatformCoupon::AUDIENCE_SPECIFIC_USERS => 'مستخدمون محددون',
                    ]),
                    Select::make('users')->label('المستخدمون')->relationship(
                        name: 'users',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->where('is_active', true)->orderBy('name'),
                    )->getOptionLabelFromRecordUsing(fn (\App\Models\User $record): string => trim($record->name.' — '.($record->phone ?: 'لا يوجد هاتف')))
                        ->multiple()->searchable(['name', 'phone'])->preload()
                        ->required(fn (Get $get): bool => $get('audience_type') === PlatformCoupon::AUDIENCE_SPECIFIC_USERS)
                        ->visible(fn (Get $get): bool => $get('audience_type') === PlatformCoupon::AUDIENCE_SPECIFIC_USERS),
                    TextInput::make('total_usage_limit')->label('إجمالي مرات الاستخدام')->numeric()->integer()->minValue(1),
                    TextInput::make('per_user_usage_limit')->label('مرات الاستخدام لكل مستخدم')->numeric()->integer()->minValue(1)->default(1),
                ]),
            Section::make('قيود التنظيف')
                ->description('ترك أي قائمة فارغة يعني أن الكوبون يشمل جميع القيم من ذلك النوع.')
                ->columns(3)
                ->visible(fn (Get $get): bool => in_array($get('section'), [PlatformCoupon::SECTION_CLEANING, PlatformCoupon::SECTION_ALL], true))
                ->schema([
                    Select::make('property_types')->label('أنواع العقارات')->multiple()->native(false)->options([
                        'apartment' => 'شقة', 'villa' => 'فيلا', 'house' => 'منزل', 'office' => 'مكتب', 'studio' => 'استديو',
                        'event_assistance' => 'مساعدة مناسبات',
                        'hourly_worker' => 'عامل بالساعة',
                    ]),
                    Select::make('cleaning_modes')->label('أنواع التنظيف')->multiple()->native(false)->options([
                        'regular' => 'تنظيف عادي', 'deep' => 'تنظيف عميق',
                    ]),
                    Select::make('event_types')->label('أنواع المناسبات')->multiple()->native(false)->options([
                        'family_dinner' => 'عشاء عائلي', 'birthday' => 'عيد ميلاد', 'large_gathering' => 'تجمع كبير', 'funeral' => 'عزاء',
                    ]),
                ]),
            Section::make('الصلاحية والحالة')
                ->columns(3)
                ->schema([
                    DatePicker::make('starts_at')->label('يبدأ في'),
                    DatePicker::make('expires_at')->label('ينتهي في')->after('starts_at'),
                    Toggle::make('is_active')->label('فعال')->default(true),
                ]),
        ]);
    }

    private static function canGenerateCouponCode(Get $get): bool
    {
        return filled($get('section'))
            && filled($get('discount_type'))
            && is_numeric($get('discount_value'))
            && (float) $get('discount_value') > 0;
    }

    private static function generateCouponCode(Get $get): string
    {
        $section = match ($get('section')) {
            PlatformCoupon::SECTION_CLEANING => 'CLEAN',
            PlatformCoupon::SECTION_RESTAURANT => 'REST',
            PlatformCoupon::SECTION_SUPERMARKET => 'SM',
            PlatformCoupon::SECTION_ALL => 'ALL',
            default => 'OFFER',
        };

        $discountValue = self::normalizeDiscountValue($get('discount_value'));
        $discount = match ($get('discount_type')) {
            PlatformCoupon::DISCOUNT_PERCENTAGE => 'P'.$discountValue,
            PlatformCoupon::DISCOUNT_FIXED => 'F'.$discountValue,
            default => $discountValue,
        };

        $referenceDate = filled($get('starts_at'))
            ? Carbon::parse((string) $get('starts_at'))
            : now();
        $baseCode = mb_strtoupper($section.'-'.$discount.'-'.$referenceDate->format('My'));

        $candidate = $baseCode;
        $suffix = 2;

        while (PlatformCoupon::query()->where('code', $candidate)->exists()) {
            $candidate = $baseCode.'-'.str_pad((string) $suffix, 2, '0', STR_PAD_LEFT);
            $suffix++;
        }

        return $candidate;
    }

    private static function normalizeDiscountValue(mixed $value): string
    {
        $normalized = number_format((float) $value, 2, '.', '');

        return rtrim(rtrim($normalized, '0'), '.');
    }
}
