<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantProducts\Pages;

use App\Filament\Resources\RestaurantProducts\RestaurantProductResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Actions\Action;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Resources\RestaurantFoodCategories\RestaurantFoodCategoryResource;

final class ListRestaurantProducts extends ListRecords
{
    protected static string $resource = RestaurantProductResource::class;

    public function getTitle(): string
    {
        return 'كتالوج الطعام — المنتجات';
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('food_categories')->label('أصناف الطعام العامة')
            ->visible(fn (): bool => RestaurantFoodCategoryResource::canViewAny())
            ->url(fn (): string => RestaurantFoodCategoryResource::getUrl('index'))];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('الكل'),
            'unreviewed' => Tab::make('بحاجة للمراجعة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('classification_status', 'unreviewed')),
            'reviewed' => Tab::make('تمت المراجعة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('classification_status', 'reviewed')),
        ];
    }
}
