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
        return $schema->components([
            Section::make('كتالوج الغرف وأسعار العمل')
                ->description('سعر مستقل لكل ساعة عمل للغرفة في وضع الحوسة والتعزيل. مدة الغرفة المقترحة تحسب آلياً ويمكن تعديلها في الحجز.')
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label('الاسم الظاهر')->required()->maxLength(150),
                    Select::make('icon_key')->label('الأيقونة')->options(fn (?CleaningRoomType $record): array => CleaningCatalogIcons::htmlOptions($record?->icon_key))->allowHtml()->searchable()->native(false)->required()->default('home'),
                    TextInput::make('regular_hourly_rate')->label('سعر ساعة الحوسة (ل.س)')->required()->numeric()->minValue(0)->step(0.01),
                    TextInput::make('deep_hourly_rate')->label('سعر ساعة التعزيل (ل.س)')->required()->numeric()->minValue(0)->step(0.01),
                    Toggle::make('is_active')->label('ظاهر في تطبيق المستخدم')->default(true),
                ]),
            Section::make('تفاصيل العمل التي يراها العميل')
                ->description('اشرح بدقة الأعمال المشمولة في الحوسة والتعزيل لهذا النوع من الغرف. تظهر النصوص في نافذة المساعدة داخل تطبيق المستخدم؛ وتُستثنى خدمات الغسيل المتخصصة ما لم تُطلب منفصلة.')
                ->columns(1)
                ->schema([
                    Textarea::make('regular_description')->label('ماذا تشمل الحوسة في هذه الغرفة؟')->rows(4)->maxLength(3000)->required(),
                    Textarea::make('deep_description')->label('ماذا يشمل التعزيل الإضافي في هذه الغرفة؟')->rows(4)->maxLength(3000)->required(),
                ]),
            Section::make('الدقائق المقترحة لكل حجم')
                ->description('هذه المدد تظهر تلقائياً في التطبيق عند إضافة الغرفة، ويمكن للعميل تعديلها قبل تأكيد السعر.')
                ->columns(2)
                ->schema([
                    TextInput::make('suggested_minutes_by_size.small.regular')->label('صغيرة · حوسة')->integer()->required()->minValue(1)->default(25),
                    TextInput::make('suggested_minutes_by_size.small.deep')->label('صغيرة · تعزيل')->integer()->required()->minValue(1)->default(50),
                    TextInput::make('suggested_minutes_by_size.medium.regular')->label('متوسطة · حوسة')->integer()->required()->minValue(1)->default(35),
                    TextInput::make('suggested_minutes_by_size.medium.deep')->label('متوسطة · تعزيل')->integer()->required()->minValue(1)->default(70),
                    TextInput::make('suggested_minutes_by_size.large.regular')->label('كبيرة · حوسة')->integer()->required()->minValue(1)->default(45),
                    TextInput::make('suggested_minutes_by_size.large.deep')->label('كبيرة · تعزيل')->integer()->required()->minValue(1)->default(90),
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
