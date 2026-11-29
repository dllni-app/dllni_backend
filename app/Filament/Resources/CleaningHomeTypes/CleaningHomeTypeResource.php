<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningHomeTypes;

use App\Filament\Clusters\CleaningCatalogCluster;
use App\Filament\Resources\CleaningHomeTypes\Pages\CreateCleaningHomeType;
use App\Filament\Resources\CleaningHomeTypes\Pages\EditCleaningHomeType;
use App\Filament\Resources\CleaningHomeTypes\Pages\ListCleaningHomeTypes;
use App\Filament\Resources\CleaningHomeTypes\Schemas\CleaningHomeTypeForm;
use App\Filament\Resources\CleaningHomeTypes\Tables\CleaningHomeTypesTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\CleaningHomeType;

final class CleaningHomeTypeResource extends Resource
{
    protected static ?string $model = CleaningHomeType::class;

    protected static ?string $cluster = CleaningCatalogCluster::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->forSection(CleaningHomeType::SECTION_PROPERTY);
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return 'تعريفات الحجز';
    }

    public static function getNavigationTooltip(): ?string
    {
        return 'العقارات والغرف والمناسبات';
    }

    public static function getModelLabel(): string
    {
        return 'عقار';
    }

    public static function getPluralModelLabel(): string
    {
        return 'العقارات';
    }

    public static function form(Schema $schema): Schema
    {
        return CleaningHomeTypeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CleaningHomeTypesTable::configure($table);
    }

    public static function canViewAny(): bool
    {
        return self::hasPermission('cleaning-home-types.view');
    }

    public static function canView(Model $record): bool
    {
        return self::hasPermission('cleaning-home-types.view');
    }

    public static function canCreate(): bool
    {
        return self::hasPermission('cleaning-home-types.create');
    }

    public static function canEdit(Model $record): bool
    {
        return self::hasPermission('cleaning-home-types.update');
    }

    public static function canDelete(Model $record): bool
    {
        return self::hasPermission('cleaning-home-types.delete');
    }

    public static function canReorderTypes(): bool
    {
        return self::hasPermission('cleaning-home-types.update');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCleaningHomeTypes::route('/'),
            'create' => CreateCleaningHomeType::route('/create'),
            'edit' => EditCleaningHomeType::route('/{record}/edit'),
        ];
    }

    private static function hasPermission(string $permission): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if ($user->hasAnyRole(['admin', 'Super Admin'])) {
            return true;
        }

        return $user->can($permission);
    }
}
