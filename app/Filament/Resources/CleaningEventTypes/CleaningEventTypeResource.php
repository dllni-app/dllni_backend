<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningEventTypes;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Clusters\CleaningCatalogCluster;
use App\Filament\Resources\CleaningEventTypes\Pages\CreateCleaningEventType;
use App\Filament\Resources\CleaningEventTypes\Pages\EditCleaningEventType;
use App\Filament\Resources\CleaningEventTypes\Pages\ListCleaningEventTypes;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Tables\Filters\TernaryFilter;
use Modules\Cleaning\Support\CleaningCatalogIcons;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningEventType;

final class CleaningEventTypeResource extends Resource
{
    protected static ?string $model = CleaningEventType::class;

    protected static ?string $cluster = CleaningCatalogCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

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
        return 'المناسبات';
    }

    public static function getModelLabel(): string
    {
        return 'مناسبة';
    }

    public static function getPluralModelLabel(): string
    {
        return 'المناسبات';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('cleaning_catalog.materials.fields.name'))->required()->maxLength(255),
            Select::make('icon_key')->label('الأيقونة')->options(fn (?CleaningEventType $record): array => CleaningCatalogIcons::htmlOptions($record?->icon_key))
                ->allowHtml()->searchable()->native(false)->required()->default('other'),
            Textarea::make('description')->label('الوصف')->rows(2)->maxLength(1000)->columnSpanFull(),
            Toggle::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active'))->default(true),
            Select::make('specialServices')->relationship('specialServices', 'name')->multiple()->searchable()->preload()->label(__('cleaning_catalog.materials.fields.available_services'))->columnSpanFull(),
            Repeater::make('fields')->relationship()->label('أسئلة الحجز')->schema([
                TextInput::make('label')->label('السؤال')->required()->maxLength(255),
                Select::make('field_type')->label('طريقة الإجابة')->required()->options([
                    'text' => __('cleaning_catalog.materials.options.text'), 'textarea' => __('cleaning_catalog.materials.options.textarea'), 'number' => __('cleaning_catalog.materials.options.number'),
                    'yes_no' => __('cleaning_catalog.materials.options.yes_no'), 'single_select' => __('cleaning_catalog.materials.options.single_select'), 'multi_select' => __('cleaning_catalog.materials.options.multi_select'),
                ]),
                TagsInput::make('options')->label(__('cleaning_catalog.materials.fields.options'))->helperText(__('cleaning_catalog.materials.fields.options_help')),
                Toggle::make('is_required')->label(__('cleaning_catalog.materials.fields.is_required'))->default(false),
                Toggle::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active'))->default(true),
            ])->columns(3)->collapsible()->itemLabel(fn (array $state): ?string => $state['label'] ?? null)
                ->addActionLabel('إضافة سؤال')->orderColumn('sort_order')->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            ViewColumn::make('icon_key')->label('الأيقونة')->state(fn (CleaningEventType $record): string => $record->icon_key ?: $record->slug)
                ->view('filament.cleaning-admin.catalog-icon'),
            TextColumn::make('name')->label(__('cleaning_catalog.materials.fields.name'))->searchable()->sortable(),
            TextColumn::make('fields.label')->label('أسئلة الحجز')->listWithLineBreaks()->limitList(3)->expandableLimitedList()->placeholder('—'),
            TextColumn::make('specialServices.name')->label('الخدمات المرتبطة')->listWithLineBreaks()->limitList(3)->expandableLimitedList()->placeholder('—'),
            AdminBooleanStatus::column('is_active', 'is_available')->label(__('cleaning_catalog.materials.fields.is_active')),
        ])->defaultSort('sort_order')->reorderable('sort_order', self::allowed('pricing.update'))
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering): Action => $action->button()->label($isReordering ? 'إنهاء الترتيب' : 'تغيير الترتيب'))
            ->filters([TernaryFilter::make('is_active')->label('ظاهر في التطبيق')])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningEventTypes::route('/'), 'create' => CreateCleaningEventType::route('/create'), 'edit' => EditCleaningEventType::route('/{record}/edit')];
    }

    public static function canViewAny(): bool
    {
        return self::allowed('pricing.view');
    }

    public static function canCreate(): bool
    {
        return self::allowed('pricing.create');
    }

    public static function canEdit(Model $record): bool
    {
        return self::allowed('pricing.update');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
