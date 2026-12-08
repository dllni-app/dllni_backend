<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterials;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningMaterials\Pages\CreateCleaningMaterial;
use App\Filament\Resources\CleaningMaterials\Pages\EditCleaningMaterial;
use App\Filament\Resources\CleaningMaterials\Pages\ListCleaningMaterials;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningMaterial;
use Modules\Cleaning\Services\CleaningMaterialInventoryService;

final class CleaningMaterialResource extends Resource
{
    protected static ?string $model = CleaningMaterial::class;

    protected static ?string $cluster = CleaningMaterialsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 13;

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.navigation');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.navigation');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('cleaning_catalog.materials.fields.name'))->required()->maxLength(255),
            FileUpload::make('image_path')
                ->label(__('cleaning_catalog.materials.fields.image'))
                ->disk('public')
                ->directory('cleaning-materials')
                    ->saveUploadedFileUsing(static fn (\Filament\Forms\Components\BaseFileUpload $component, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile $file): string => \App\Support\DirectImageVariants::store($file, $component->getDiskName(), $component->getDirectory() ?? 'images'))
                ->image()
                ->imageEditor()
                ->maxSize(5120),
            Select::make('cleaning_material_type_id')->label(__('cleaning_catalog.materials.fields.type'))->relationship('materialType', 'name')->searchable()->preload()->required()
                ->disabled(fn (?CleaningMaterial $record): bool => $record?->hasStockOrHistory() ?? false),
            TextInput::make('stock_quantity')->label(__('cleaning_catalog.materials.fields.stock'))->numeric()->minValue(0)->required()->suffix(__('cleaning_catalog.materials.fields.unit'))
                ->disabled(fn (?CleaningMaterial $record): bool => $record !== null)
                ->helperText('تغيير رصيد مادة موجودة يتم من إجراء ضبط المخزون لتسجيل الحركة وسببها.'),
            TextInput::make('low_stock_threshold')->label(__('cleaning_catalog.materials.fields.low_stock_at'))->numeric()->minValue(0)->required(),
            Toggle::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active'))->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('cleaning_catalog.materials.fields.name'))->searchable()->sortable(),
            TextColumn::make('materialType.name')->label(__('cleaning_catalog.materials.fields.type'))->searchable(),
            TextColumn::make('image_path')->label(__('cleaning_catalog.materials.fields.image'))->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('materialType.unit.symbol')->label(__('cleaning_catalog.materials.fields.unit'))->placeholder('—'),
            TextColumn::make('stock_quantity')->label(__('cleaning_catalog.materials.fields.stock'))->numeric(decimalPlaces: 3, locale: 'en')->sortable(),
            TextColumn::make('low_stock_threshold')->label(__('cleaning_catalog.materials.fields.low_stock_at'))->numeric(decimalPlaces: 3)->toggleable(isToggledHiddenByDefault: true),
            AdminBooleanStatus::column('is_low_stock')->label(__('admin_boolean_status.stock_status'))->state(fn (CleaningMaterial $record): bool => $record->isLowStock()),
            AdminBooleanStatus::column('is_active', 'is_available')->label(__('cleaning_catalog.materials.fields.is_active')),
            TextColumn::make('updated_at')->label(__('cleaning_catalog.materials.fields.updated_at'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            TernaryFilter::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active')),
            SelectFilter::make('cleaning_material_type_id')->label(__('cleaning_catalog.materials.fields.type'))->relationship('materialType', 'name')->searchable()->preload(),
            TernaryFilter::make('low_stock')->label(__('admin_boolean_status.stock_status'))
                ->trueLabel(__('admin_boolean_status.low_stock'))
                ->falseLabel(__('admin_boolean_status.sufficient_stock'))
                ->queries(
                    true: fn (Builder $query): Builder => $query->whereColumn('stock_quantity', '<=', 'low_stock_threshold'),
                    false: fn (Builder $query): Builder => $query->whereColumn('stock_quantity', '>', 'low_stock_threshold'),
                    blank: fn (Builder $query): Builder => $query,
                ),
        ])->recordActions([
            EditAction::make(),
            Action::make('movements')->label('حركات المادة')
                ->icon('heroicon-o-clock')
                ->visible(fn (): bool => \App\Filament\Resources\CleaningMaterialMovements\CleaningMaterialMovementResource::canViewAny())
                ->url(fn (CleaningMaterial $record): string => \App\Filament\Resources\CleaningMaterialMovements\CleaningMaterialMovementResource::getUrl('index', [
                    'filters' => ['cleaning_material_id' => ['value' => $record->id]],
                ])),
            Action::make('adjust_stock')
                ->label('ضبط المخزون')
                ->icon('heroicon-o-adjustments-horizontal')
                ->visible(fn (): bool => self::allowed('pricing.update'))
                ->form([
                    TextInput::make('stock_quantity')->label('الرصيد الجديد')->required()->numeric()->minValue(0)->step(0.001),
                    Textarea::make('note')->label('سبب ضبط المخزون')->required()->maxLength(2000),
                ])
                ->fillForm(fn (CleaningMaterial $record): array => ['stock_quantity' => $record->stock_quantity])
                ->action(function (CleaningMaterial $record, array $data): void {
                    app(CleaningMaterialInventoryService::class)->adjustStock($record, auth()->user(), (float) $data['stock_quantity'], (string) $data['note']);
                    Notification::make()->title('تم ضبط المخزون وتسجيل الحركة')->success()->send();
                }),
        ])->defaultSort('name');
    }

    public static function getEloquentQuery(): Builder
    {
        // Avoid loading the unit separately for every inventory row.
        return parent::getEloquentQuery()->with(['materialType.unit']);
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningMaterials::route('/'), 'create' => CreateCleaningMaterial::route('/create'), 'edit' => EditCleaningMaterial::route('/{record}/edit')];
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
        return self::allowed('pricing.delete') && $record instanceof CleaningMaterial && ! $record->hasStockOrHistory();
    }

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
