<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantOwners;

use App\Enums\UserModuleType;
use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\RestaurantOwners\Pages\CreateRestaurantOwner;
use App\Filament\Resources\RestaurantOwners\Pages\EditRestaurantOwner;
use App\Filament\Resources\RestaurantOwners\Pages\ListRestaurantOwners;
use App\Filament\Resources\RestaurantOwners\Pages\ViewRestaurantOwner;
use App\Filament\Resources\RestaurantOwners\Schemas\RestaurantOwnerForm;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\ViewAction;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class RestaurantOwnerResource extends Resource
{
    use AuthorizesPlatformAdminResource;

    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 31;

    protected static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::restaurants();
    }

    public static function getNavigationLabel(): string
    {
        return 'مالكو المطاعم';
    }

    public static function getModelLabel(): string
    {
        return __('admin_resources.restaurant_owner.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin_resources.restaurant_owner.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return RestaurantOwnerForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('بيانات مالك المطعم')->schema([
                TextEntry::make('name')->label('الاسم'),
                TextEntry::make('phone')->label('الهاتف')->placeholder('—'),
                TextEntry::make('email')->label('البريد الإلكتروني')->placeholder('—'),
                TextEntry::make('restaurants.name')->label('المطاعم المرتبطة')->listWithLineBreaks()->placeholder('لا توجد مطاعم مرتبطة'),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('الاسم')->searchable()->sortable(),
            TextColumn::make('phone')->label('الهاتف')->searchable()->placeholder('—'),
            TextColumn::make('email')->label('البريد الإلكتروني')->searchable()->toggleable(),
            TextColumn::make('restaurants.name')->label('المطاعم المرتبطة')->listWithLineBreaks()->placeholder('—'),
        ])->recordActions([ViewAction::make()])->defaultSort('name');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('module_type', UserModuleType::RestaurantSeller)->with('restaurants');
    }

    public static function canViewAny(): bool
    {
        return self::dashboardAllowed('restaurants.view');
    }

    public static function canView(Model $record): bool
    {
        return self::dashboardAllowed('restaurants.view');
    }

    public static function canCreate(): bool
    {
        return self::dashboardAllowed('restaurants.create');
    }

    public static function canEdit(Model $record): bool
    {
        return self::dashboardAllowed('restaurants.update');
    }

    public static function canDelete(Model $record): bool
    {
        return self::dashboardAllowed('restaurants.delete');
    }

    public static function getPages(): array
    {
        return ['index' => ListRestaurantOwners::route('/'), 'create' => CreateRestaurantOwner::route('/create'), 'view' => ViewRestaurantOwner::route('/{record}'), 'edit' => EditRestaurantOwner::route('/{record}/edit')];
    }
}
