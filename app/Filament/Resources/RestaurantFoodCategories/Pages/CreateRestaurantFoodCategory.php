<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantFoodCategories\Pages;

use App\Filament\Resources\RestaurantFoodCategories\RestaurantFoodCategoryResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;
use Modules\Resturants\Models\FoodDiscoveryCategory;

final class CreateRestaurantFoodCategory extends CreateRecord
{
    protected static string $resource = RestaurantFoodCategoryResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $base = Str::limit(Str::slug($data['name_en'] ?? $data['name_ar']), 45, '');
        $data['slug'] = ($base !== '' ? $base : 'food').'-'.Str::lower((string) Str::ulid());
        $data['sort_order'] = (int) FoodDiscoveryCategory::query()->max('sort_order') + 1;

        return $data;
    }
}
