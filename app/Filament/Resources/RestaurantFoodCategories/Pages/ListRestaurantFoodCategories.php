<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantFoodCategories\Pages;

use App\Filament\Resources\RestaurantFoodCategories\RestaurantFoodCategoryResource;
use Filament\Actions\CreateAction;
use Filament\Actions\Action;
use App\Filament\Resources\RestaurantProducts\RestaurantProductResource;
use Filament\Resources\Pages\ListRecords;

final class ListRestaurantFoodCategories extends ListRecords
{
    protected static string $resource = RestaurantFoodCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('products')->label('المنتجات')
            ->visible(fn (): bool => RestaurantProductResource::canViewAny())
            ->url(fn (): string => RestaurantProductResource::getUrl('index')), CreateAction::make()];
    }
}
