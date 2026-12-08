<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantFoodCategories;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\RestaurantFoodCategories\Pages\CreateRestaurantFoodCategory;
use App\Filament\Resources\RestaurantFoodCategories\Pages\EditRestaurantFoodCategory;
use App\Filament\Resources\RestaurantFoodCategories\Pages\ListRestaurantFoodCategories;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Resturants\Models\FoodDiscoveryCategory;

final class RestaurantFoodCategoryResource extends Resource
{
    use AuthorizesPlatformAdminResource;

    protected static ?string $model = FoodDiscoveryCategory::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;
    protected static ?string $navigationLabel = 'أصناف الطعام العامة';
    protected static ?int $navigationSort = 6;
    protected static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::restaurants();
    }

    public static function getModelLabel(): string
    {
        return 'صنف طعام عام';
    }

    public static function getPluralModelLabel(): string
    {
        return 'أصناف الطعام العامة';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('صنف الطعام')
                ->description('هذه الأصناف مشتركة بين المطاعم وليست تصنيفات المنيو المحلية.')
                ->schema([
                    TextInput::make('name_ar')->label('الاسم بالعربية')->required()->maxLength(120),
                    TextInput::make('name_en')->label('الاسم بالإنجليزية')->maxLength(120),
                    \Filament\Forms\Components\TagsInput::make('aliases')->label('مرادفات البحث')->nestedRecursiveRules(['string', 'max:80']),
                    Toggle::make('is_active')->label('فعال للاكتشاف')->default(true),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name_ar')->label('الصنف')->searchable()->sortable(),
            TextColumn::make('name_en')->label('الاسم بالإنجليزية')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('slug')->label('الرمز الثابت')->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('products_count')->counts('products')->label('المنتجات')->sortable(),
            TextColumn::make('sort_order')->label('الترتيب')->sortable()->toggleable(isToggledHiddenByDefault: true),
            AdminBooleanStatus::column('is_active')->label('فعال'),
        ])->recordActions([EditAction::make()])->defaultSort('sort_order')
            ->reorderable('sort_order', fn (): bool => self::dashboardAllowed('restaurant_catalog.update'))
            ->authorizeReorder(fn (): bool => self::dashboardAllowed('restaurant_catalog.update'))
            ->beforeReordering(function (array $order): void {
                abort_unless(self::dashboardAllowed('restaurant_catalog.update'), 403);
                // Global ordering requires the full set, never a filtered subset.
                $actual = FoodDiscoveryCategory::query()->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
                $submitted = collect($order)->map(fn ($id): string => (string) $id)->sort()->values()->all();
                if ($actual !== $submitted) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['order' => 'امسح البحث واعرض جميع الأصناف قبل إعادة الترتيب.']);
                }
            });
    }

    public static function canViewAny(): bool
    {
        return self::dashboardAllowed('restaurant_catalog.view');
    }

    public static function canView(Model $record): bool
    {
        return self::dashboardAllowed('restaurant_catalog.view');
    }

    public static function canCreate(): bool
    {
        return self::dashboardAllowed('restaurant_catalog.create');
    }

    public static function canEdit(Model $record): bool
    {
        return self::dashboardAllowed('restaurant_catalog.update');
    }

    public static function canDelete(Model $record): bool
    {
        return false; // Keep foreign-key identities stable for all products.
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRestaurantFoodCategories::route('/'),
            'create' => CreateRestaurantFoodCategory::route('/create'),
            'edit' => EditRestaurantFoodCategory::route('/{record}/edit'),
        ];
    }
}
