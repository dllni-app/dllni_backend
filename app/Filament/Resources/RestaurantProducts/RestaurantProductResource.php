<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantProducts;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\RestaurantProducts\Pages\EditRestaurantProductClassification;
use App\Filament\Resources\RestaurantProducts\Pages\ListRestaurantProducts;
use App\Filament\Resources\RestaurantProducts\Pages\ViewRestaurantProduct;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Resturants\Models\Product;

final class RestaurantProductResource extends Resource
{
    use AuthorizesPlatformAdminResource;

    protected static ?int $navigationSort = 5;

    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $navigationLabel = 'كتالوج الطعام';

    // Available only to platform users with restaurant_catalog.view.
    protected static bool $shouldRegisterNavigation = true;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::restaurants();
    }

    public static function getModelLabel(): string
    {
        return __('admin_resources.restaurant_product.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin_resources.restaurant_product.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('تصنيف المنتج للعرض في دلّني')
                ->description('تتم مراجعة التصنيف يدوياً. الصلصات والمكونات الإضافية لا تظهر كوجبات مستقلة.')
                ->schema([
                    Select::make('catalog_role')
                        ->label('طريقة البيع')
                        ->options([
                            'independent' => 'منتج مستقل يمكن طلبه',
                            'modifier_only' => 'إضافة أو مكوّن لا يُطلب منفرداً',
                        ])->required()->native(false)->live(),
                    Select::make('product_kind')
                        ->label('نوع المنتج')
                        ->options([
                            'main_dish' => 'وجبة رئيسية',
                            'combo_meal' => 'وجبة كومبو',
                            'side_dish' => 'طبق جانبي',
                            'beverage' => 'مشروب',
                            'dessert' => 'حلوى',
                            'standalone_sauce' => 'صلصة تباع مستقلة',
                            'other' => 'أخرى',
                        ])->required(fn ($get): bool => $get('catalog_role') !== 'modifier_only')->hidden(fn ($get): bool => $get('catalog_role') === 'modifier_only')->native(false)->live(),
                    Select::make('primary_food_category_id')
                        ->label('التصنيف العام للطعام')
                        ->relationship('foodCategory', 'name_ar')
                        ->searchable()->preload()->native(false)->hidden(fn ($get): bool => $get('catalog_role') === 'modifier_only'),
                    Select::make('item_type')->label('شكل التقديم')
                        ->options([
                            'sandwich' => 'ساندويش', 'burger' => 'برغر', 'pizza' => 'بيتزا',
                            'meal' => 'وجبة', 'combo' => 'كومبو', 'family_meal' => 'عائلية',
                            'dish' => 'طبق', 'breakfast' => 'فطور', 'appetizer' => 'مقبلات',
                            'side' => 'جانبي', 'salad' => 'سلطة', 'dessert' => 'حلوى',
                            'drink' => 'مشروب', 'other' => 'أخرى',
                        ])->searchable()->native(false)->required(fn ($get): bool => $get('catalog_role') !== 'modifier_only')->hidden(fn ($get): bool => $get('catalog_role') === 'modifier_only'),
                    Select::make('included_components')->label('المكونات المشمولة بالسعر')
                        ->multiple()->options(['side' => 'طبق جانبي', 'beverage' => 'مشروب', 'dessert' => 'حلوى', 'sauce' => 'صوص'])->native(false)->hidden(fn ($get): bool => $get('catalog_role') === 'modifier_only'),
                    \Filament\Forms\Components\TextInput::make('servings')->label('عدد الأشخاص الذين تكفيهم الوجبة')->integer()->minValue(1)->maxValue(50)->hidden(fn ($get): bool => $get('catalog_role') === 'modifier_only'),
                    \Filament\Forms\Components\TagsInput::make('ingredient_exclusions')
                        ->label('مكونات أكد المطعم عدم وجودها في الوصفة')
                        ->helperText('لا تعتمد على الوصف وحده. هذه بيانات وصفة وليست ضماناً لعدم التلوث المتبادل.')->nestedRecursiveRules(['string', 'max:80']),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->searchPlaceholder('ابحث باسم المنتج أو المطعم')
            ->columns([
                ImageColumn::make('image')->label('')->circular()
                    ->getStateUsing(fn (Product $record): ?string => $record->getFirstMediaUrl('primary-image') ?: null),
                TextColumn::make('name')->label('المنتج')->searchable()->sortable(),
                TextColumn::make('restaurant.name')->label('المطعم')->searchable()->sortable(),
                TextColumn::make('category.name')->label('تصنيف المطعم')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('product_kind')->label('نوع المنتج')->placeholder('غير مصنف')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('item_type')->label('شكل التقديم')->placeholder('غير مصنف')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('catalog_role')->label('طبيعة المنتج')->badge()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('classification_status')->label('مراجعة التصنيف')->badge()->formatStateUsing(fn (?string $state): string => $state === 'reviewed' ? 'تمت المراجعة' : 'بحاجة للمراجعة'),
                TextColumn::make('foodCategory.name_ar')->label('تصنيف الطعام العام')->placeholder('—')->toggleable(),
                TextColumn::make('price')->label('السعر الأساسي')->money(config('app.currency', 'SYP'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('effective_price')->label('السعر الفعلي')
                    ->state(fn (Product $record): float => $record->effectivePrice())
                    ->money(config('app.currency', 'SYP')),
                TextColumn::make('stock_quantity')->label('المخزون')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('low_stock_threshold')->label('حد التنبيه')->sortable()->toggleable(isToggledHiddenByDefault: true),
                AdminBooleanStatus::column('is_available')->label('متاح')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('availability_mode')->label('حالة التوفر')
                    ->state(fn (Product $record): string => $record->availabilityMode())->badge()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['restaurant', 'category', 'media', 'offers']))
            ->filters([
                SelectFilter::make('restaurant_id')->label('المطعم')->relationship('restaurant', 'name')->searchable()->preload(),
                Filter::make('low_stock')->label('مخزون منخفض')
                    ->query(fn (Builder $query): Builder => $query->whereColumn('stock_quantity', '<=', 'low_stock_threshold')),
                Filter::make('needs_review')->label('بحاجة لمراجعة')
                    ->query(fn (Builder $query): Builder => $query->where('classification_status', 'unreviewed')),
                Filter::make('unavailable')->label('غير متاح')
                    ->query(fn (Builder $query): Builder => $query->where('is_available', false)),
            ])
            ->recordActions([\Filament\Actions\ViewAction::make(), \Filament\Actions\EditAction::make()->label('تصنيف')])
            ->defaultSort('updated_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('بيانات المنتج')->schema([
                ImageEntry::make('image')->label('الصورة')->circular()
                    ->getStateUsing(fn (Product $record): ?string => $record->getFirstMediaUrl('primary-image') ?: null),
                TextEntry::make('name')->label('الاسم'),
                TextEntry::make('restaurant.name')->label('المطعم'),
                TextEntry::make('category.name')->label('التصنيف')->placeholder('—'),
                TextEntry::make('product_kind')->label('نوع المنتج')->placeholder('غير مصنف'),
                TextEntry::make('item_type')->label('شكل التقديم')->placeholder('غير مصنف'),
                TextEntry::make('servings')->label('عدد الحصص')->placeholder('غير محدد'),
                TextEntry::make('catalog_role')->label('طريقة البيع')->placeholder('—'),
                TextEntry::make('classification_status')->label('حالة المراجعة')->placeholder('—'),
                TextEntry::make('foodCategory.name_ar')->label('تصنيف الطعام العام')->placeholder('—'),
                TextEntry::make('price')->label('السعر')->money(config('app.currency', 'SYP')),
                TextEntry::make('discounted_price')->label('سعر الخصم المباشر')->money(config('app.currency', 'SYP'))->placeholder('—'),
                TextEntry::make('effective_price')->label('السعر الفعلي')->state(fn (Product $record): float => $record->effectivePrice())->money(config('app.currency', 'SYP')),
                AdminBooleanStatus::entry('is_available')->label('متاح'),
                TextEntry::make('unavailable_until')->label('غير متاح حتى')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('availability_note')->label('ملاحظة التوفر')->placeholder('—')->columnSpanFull(),
                TextEntry::make('description')->label('الوصف')->placeholder('—')->columnSpanFull(),
            ])->columns(3),
            Section::make('تفاصيل التوفر والمخزون')->schema([
                TextEntry::make('stock_quantity')->label('المخزون'),
                TextEntry::make('low_stock_threshold')->label('حد المخزون المنخفض'),
                TextEntry::make('preparation_time')->label('وقت التحضير')->suffix(' دقيقة')->placeholder('—'),
            ])->columns(3)->collapsible()->collapsed(),
            Section::make('المخزون المرتبط')->schema([
                RepeatableEntry::make('inventoryItems')->label('')
                    ->schema([
                        TextEntry::make('name')->label('المادة'),
                        TextEntry::make('unit')->label('الوحدة'),
                        TextEntry::make('quantity')->label('الكمية الحالية'),
                        TextEntry::make('pivot.quantity_used')->label('الاستهلاك للمنتج'),
                    ])->columns(4),
            ])->collapsible()->collapsed()->visible(fn (Product $record): bool => $record->inventoryItems()->exists()),
            Section::make('العروض المرتبطة')->schema([
                RepeatableEntry::make('offers')->label('')
                    ->schema([
                        TextEntry::make('name')->label('العرض'),
                        TextEntry::make('discount_type')->label('النوع')->formatStateUsing(fn ($state): string => $state?->value ?? (string) $state),
                        TextEntry::make('discount_value')->label('القيمة'),
                        AdminBooleanStatus::entry('is_active')->label('فعال'),
                        TextEntry::make('ends_at')->label('ينتهي')->dateTime('Y-m-d H:i')->placeholder('—'),
                    ])->columns(5),
            ])->collapsible()->collapsed()->visible(fn (Product $record): bool => $record->offers()->exists()),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['restaurant', 'category', 'foodCategory', 'media', 'inventoryItems', 'offers']);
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
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return self::dashboardAllowed('restaurant_catalog.update');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRestaurantProducts::route('/'),
            'view' => ViewRestaurantProduct::route('/{record}'),
            'edit' => EditRestaurantProductClassification::route('/{record}/edit'),
        ];
    }
}
