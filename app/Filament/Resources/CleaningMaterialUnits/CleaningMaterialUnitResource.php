<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterialUnits;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningMaterialUnits\Pages\CreateCleaningMaterialUnit;
use App\Filament\Resources\CleaningMaterialUnits\Pages\EditCleaningMaterialUnit;
use App\Filament\Resources\CleaningMaterialUnits\Pages\ListCleaningMaterialUnits;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningMaterialUnit;

final class CleaningMaterialUnitResource extends Resource
{
    protected static ?string $model = CleaningMaterialUnit::class;

    protected static ?string $cluster = CleaningMaterialsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 28;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.units');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singulars.material_unit');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.units');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('cleaning_catalog.materials.fields.name'))->required(),
            TextInput::make('code')->label(__('cleaning_catalog.materials.fields.code'))->required()->unique(ignoreRecord: true),
            TextInput::make('symbol')->label(__('cleaning_catalog.materials.fields.symbol')),
            Toggle::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active'))->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('cleaning_catalog.materials.fields.name'))->searchable()->sortable(),
            TextColumn::make('code')->label(__('cleaning_catalog.materials.fields.code'))->searchable(),
            TextColumn::make('symbol')->label(__('cleaning_catalog.materials.fields.symbol'))->placeholder('—'),
            AdminBooleanStatus::column('is_active', 'is_available')->label(__('cleaning_catalog.materials.fields.is_active')),
        ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningMaterialUnits::route('/'), 'create' => CreateCleaningMaterialUnit::route('/create'), 'edit' => EditCleaningMaterialUnit::route('/{record}/edit')];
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
        return self::allowed('pricing.delete');
    }

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
