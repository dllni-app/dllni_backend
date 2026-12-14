<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningRoomTypes;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Clusters\CleaningCatalogCluster;
use App\Filament\Resources\CleaningRoomTypes\Pages\CreateCleaningRoomType;
use App\Filament\Resources\CleaningRoomTypes\Pages\EditCleaningRoomType;
use App\Filament\Resources\CleaningRoomTypes\Pages\ListCleaningRoomTypes;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\ViewColumn;
use Modules\Cleaning\Support\CleaningCatalogIcons;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningRoomType;

final class CleaningRoomTypeResource extends Resource
{
    protected static ?string $model = CleaningRoomType::class;

    protected static ?string $cluster = CleaningCatalogCluster::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home-modern';

    protected static ?int $navigationSort = 25;

    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && ! \App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource::canViewAny();
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return 'الغرف وأسعار الساعة';
    }

    public static function getModelLabel(): string
    {
        return 'نوع غرفة';
    }

    public static function getPluralModelLabel(): string
    {
        return 'الغرف';
    }

    public static function canViewAny(): bool
    {
        return self::authorized('pricing.view');
    }

    public static function canCreate(): bool
    {
        return self::authorized('pricing.update');
    }

    public static function canEdit(Model $record): bool
    {
        return self::authorized('pricing.update');
    }

    public static function canDelete(Model $record): bool
    {
        if (! self::authorized('pricing.update')) {
            return false;
        }

        // Real deletion is allowed for catalog records that have never been
        // used. Historical bookings keep their room codes and price snapshots;
        // deactivate an already-used type instead of destroying its meaning.
        if (\Modules\Cleaning\Models\CleaningBookingRoom::query()
            ->where('room_type', $record->code)->exists()) {
            return false;
        }
        return ! \Modules\Cleaning\Models\CleaningBooking::query()
            ->where('property_details', 'like', '%"'.$record->code.'"%')
            ->exists();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Section::make('بيانات الغرفة')
                ->description('حدد الاسم والأيقونة اللذين يراهما العميل عند اختيار الغرف.')
                ->icon('heroicon-o-home-modern')
                ->columns(1)
                ->schema([
                    TextInput::make('name')
                        ->label('اسم نوع الغرفة')
                        ->placeholder('مثال: غرفة دراسة')
                        ->helperText('اختر اسماً واضحاً للعميل. يمكن إضافة أي نوع جديد دون تعديل التطبيق.')
                        ->required()->maxLength(150),
                    Select::make('icon_key')
                        ->label('أيقونة الغرفة')
                        ->placeholder('ابحث عن أيقونة واخترها')
                        ->options(fn (?CleaningRoomType $record): array => CleaningCatalogIcons::htmlOptions($record?->icon_key))
                        ->allowHtml()->searchable()->native(false)->optionsLimit(60)
                        ->rule(fn (?CleaningRoomType $record) => \Illuminate\Validation\Rule::in(array_keys(CleaningCatalogIcons::htmlOptions($record?->icon_key))))
                        ->helperText('اختر من مكتبة الأيقونات بالبحث عن الاسم العربي أو الإنجليزي. تُعرض الأيقونة المختارة مباشرة في التطبيق.')
                        ->required()->default('home'),
                    Toggle::make('is_active')
                        ->label('إظهار الغرفة في تطبيق المستخدم')
                        ->helperText('عند الإخفاء لا يمكن اختيار هذه الغرفة في طلب جديد، وتبقى الحجوزات السابقة محفوظة.')
                        ->default(true),
                ]),
            Section::make('مسودة حدود المساحة بالمتر المربع')
                ->description('حدود مشتركة لنوع الغرفة في جميع المنشآت. لا تؤثر هذه المسودة على الحجوزات أو الأسعار المنشورة.')
                ->columnSpanFull()->columns(3)
                ->schema([
                    TextInput::make('area_measurement_draft.small')->label('نهاية الصغير')->suffix('م²')
                        ->numeric()->minValue(0.01)->maxValue(9999999999)->step(0.01)
                        ->requiredWith(['area_measurement_draft.medium', 'area_measurement_draft.large']),
                    TextInput::make('area_measurement_draft.medium')->label('نهاية الوسط')->suffix('م²')
                        ->numeric()->minValue(0.01)->maxValue(9999999999)->step(0.01)
                        ->gt('area_measurement_draft.small')
                        ->requiredWith(['area_measurement_draft.small', 'area_measurement_draft.large']),
                    TextInput::make('area_measurement_draft.large')->label('نهاية الكبير')->suffix('م²')
                        ->numeric()->minValue(0.01)->maxValue(9999999999)->step(0.01)
                        ->gt('area_measurement_draft.medium')
                        ->requiredWith(['area_measurement_draft.small', 'area_measurement_draft.medium']),
                ]),

            Section::make('مسودة تعرفة المتر الزائد')
                ->description('لا تفعّل التسعير أو تغيّر التعرفة المنشورة.')
                ->columnSpanFull()->columns(2)
                ->schema([
                    TextInput::make('area_measurement_draft.regular.extraPrice')->label('الحوسة: سعر المتر الزائد')->suffix('ل.س')
                        ->numeric()->minValue(0)->maxValue(9999999999)->step(0.01),
                    TextInput::make('area_measurement_draft.regular.extraMinutes')->label('الحوسة: وقت المتر الزائد')->suffix('دقيقة')
                        ->numeric()->minValue(0)->maxValue(9999999999)->step(0.01),
                    TextInput::make('area_measurement_draft.deep.extraPrice')->label('التعزيل: سعر المتر الزائد')->suffix('ل.س')
                        ->numeric()->minValue(0)->maxValue(9999999999)->step(0.01),
                    TextInput::make('area_measurement_draft.deep.extraMinutes')->label('التعزيل: وقت المتر الزائد')->suffix('دقيقة')
                        ->numeric()->minValue(0)->maxValue(9999999999)->step(0.01),
                ]),

            Section::make('تعرفة ساعة التنظيف')
                ->description('سعر الساعة الذي يدفعه العميل، شاملاً حصة الإدارة. لا تُضاف العمولة فوقه.')
                ->icon('heroicon-o-calculator')
                ->columns(1)
                ->schema([
                    TextInput::make('regular_hourly_rate')
                        ->label('سعر ساعة الحوسة')->suffix('ل.س / ساعة')
                        ->helperText('سعر التنظيف الاعتيادي. تُحسب تكلفة الغرفة بضرب سعر الساعة في مدة العمل بالدقائق ÷ 60.')
                        ->required()->numeric()->minValue(0)->step(0.01),
                    TextInput::make('deep_hourly_rate')
                        ->label('سعر ساعة التعزيل')->suffix('ل.س / ساعة')
                        ->helperText('سعر التنظيف العميق لنفس الغرفة، دون احتساب المواد والخدمات الخاصة المطلوبة بشكل منفصل.')
                        ->required()->numeric()->minValue(0)->step(0.01),
                ]),
            Section::make('ما الذي يشمله التنظيف؟')
                ->description('اكتب وصفاً مختصراً لما سيحصل عليه العميل. تظهر هذه النصوص في التطبيق عند اختيار نوع التنظيف.')
                ->icon('heroicon-o-document-text')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    Textarea::make('regular_description')
                        ->label('الحوسة (التنظيف الاعتيادي)')
                        ->placeholder('مثال: تنظيف الأرضيات والأسطح المتاحة وإزالة الغبار والترتيب ضمن نطاق الغرفة.')
                        ->helperText('اذكر الأعمال المشمولة بوضوح. لا تذكر خدمة خاصة تُطلب وتُسعّر منفصلة ضمن هذا الوصف.')
                        ->rows(4)->maxLength(3000)->required(),
                    Textarea::make('deep_description')
                        ->label('التعزيل (التنظيف العميق)')
                        ->placeholder('مثال: تشمل الحوسة مع تنظيف الزوايا والحواف والأوساخ المتراكمة في الأماكن التي يمكن الوصول إليها بأمان.')
                        ->helperText('وضح ما يزيده التعزيل على الحوسة، وأي حدود مهمة للخدمة.')
                        ->rows(4)->maxLength(3000)->required(),
                ]),
            Section::make('مدة العمل المقترحة')
                ->description('حدد الوقت الافتراضي بالدقائق لكل حجم ونوع تنظيف. يساعد ذلك العميل على تقدير التكلفة، ويمكن تعديل المدة قبل تأكيد السعر.')
                ->icon('heroicon-o-clock')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextInput::make('suggested_minutes_by_size.small.regular')->label('صغيرة - حوسة')->suffix('دقيقة')->integer()->required()->minValue(1)->default(25),
                    TextInput::make('suggested_minutes_by_size.small.deep')->label('صغيرة - تعزيل')->suffix('دقيقة')->integer()->required()->minValue(1)->default(50),
                    TextInput::make('suggested_minutes_by_size.medium.regular')->label('متوسطة - حوسة')->suffix('دقيقة')->integer()->required()->minValue(1)->default(35),
                    TextInput::make('suggested_minutes_by_size.medium.deep')->label('متوسطة - تعزيل')->suffix('دقيقة')->integer()->required()->minValue(1)->default(70),
                    TextInput::make('suggested_minutes_by_size.large.regular')->label('كبيرة - حوسة')->suffix('دقيقة')->integer()->required()->minValue(1)->default(45),
                    TextInput::make('suggested_minutes_by_size.large.deep')->label('كبيرة - تعزيل')->suffix('دقيقة')->integer()->required()->minValue(1)->default(90),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            ViewColumn::make('icon_key')->label('الأيقونة')->view('filament.cleaning-admin.catalog-icon'),
            TextColumn::make('name')->label('الغرفة')->searchable()->sortable(),
            TextColumn::make('regular_hourly_rate')->label('ساعة الحوسة')->numeric(decimalPlaces: 2)->sortable(),
            TextColumn::make('deep_hourly_rate')->label('ساعة التعزيل')->numeric(decimalPlaces: 2)->sortable(),
            AdminBooleanStatus::column('is_active', 'is_available')->label('متاح')->sortable(),
        ])->filters([
            TernaryFilter::make('is_active')
                ->label('ظهور النوع في تطبيق المستخدم')
                ->trueLabel('الأنواع الظاهرة')
                ->falseLabel('الأنواع المخفية'),
        ])->defaultSort('sort_order')->reorderable('sort_order', self::authorized('pricing.update'))
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering): Action => $action->button()->label($isReordering ? 'إنهاء الترتيب' : 'تغيير الترتيب'))
            ->recordActions([
            EditAction::make(),
            Action::make('archiveRoom')->label('إخفاء النوع من التطبيق')
                ->icon('heroicon-o-eye-slash')->color('warning')
                ->visible(static fn (CleaningRoomType $record): bool => $record->is_active && self::authorized('pricing.update'))
                ->requiresConfirmation()
                ->action(static fn (CleaningRoomType $record) => $record->update(['is_active' => false])),
            DeleteAction::make()
                ->label('حذف النوع غير المستخدم')
                ->visible(static fn (CleaningRoomType $record): bool => self::canDelete($record))
                ->requiresConfirmation(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCleaningRoomTypes::route('/'),
            'create' => CreateCleaningRoomType::route('/create'),
            'edit' => EditCleaningRoomType::route('/{record}/edit'),
        ];
    }

    private static function authorized(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission) || $user->can('settings.update'));
    }
}
