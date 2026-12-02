<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Services\RestaurantMealIndexDocument;
use Modules\Supermarket\Models\SmProduct;
use Modules\Supermarket\Models\SmStore;

final class MeilisearchCatalogProjection
{
    public const KINDS = ['restaurants', 'meals', 'stores', 'products'];

    public function query(string $kind): Builder
    {
        return match ($kind) {
            'restaurants' => Restaurant::query()->with('cuisineTypes'),
            'meals' => RestaurantMealIndexDocument::query(),
            'stores' => SmStore::query(),
            'products' => SmProduct::query()->with(['store', 'category']),
            default => throw new \InvalidArgumentException('Unknown catalog kind.'),
        };
    }

    public function fields(string $kind, Model $model): array
    {
        return ['id'=>(int) $model->getKey()] + match ($kind) {
            'restaurants' => [
                'name'=>(string) $model->name, 'description'=>(string) $model->description,
                'city'=>(string) $model->city,
                'district'=>(string) $model->district,
                'cuisine_type'=>$model->cuisineTypes->pluck('slug')->sort()->values()->all(),
                'cuisine_names'=>$model->cuisineTypes->pluck('name')->sort()->values()->all(),
                'price_range'=>$model->price_range?->value,
                'average_rating'=>(float) $model->average_rating,
                'is_active'=>(bool) $model->is_active, 'is_featured'=>(bool) $model->is_featured,
            ],
            'meals' => $this->mealFields($model),
            'stores' => [
                'name'=>(string) $model->name, 'description'=>(string) $model->description,
                'city'=>(string) $model->city,
                'average_rating'=>(float) $model->average_rating,
                'is_active'=>(bool) $model->is_active, 'is_featured'=>(bool) $model->is_featured,
            ],
            'products' => [
                'name'=>(string) $model->name, 'description'=>(string) $model->description,
                'price'=>(float) $model->price, 'is_available'=>(bool) $model->is_available,
                'category_id'=>$model->category_id === null ? null : (int) $model->category_id,
                'category_name'=>(string) $model->category?->name,
                'store_id'=>(int) $model->store_id, 'store_name'=>(string) $model->store?->name,
                'barcode'=>(string) $model->barcode,
                'master_product_id'=>$model->master_product_id === null ? null : (int) $model->master_product_id,
            ],
            default => throw new \InvalidArgumentException('Unknown catalog kind.'),
        };
    }

    private function mealFields(Model $product): array
    {
        $fields = RestaurantMealIndexDocument::fields($product);
        $minutes = (int) ($fields['preparation_time'] ?? 0);
        if ($minutes <= 0) $minutes = (int) ($fields['restaurant_preparation_max'] ?? 0);
        // Missing/zero preparation times must not match a maximum-time filter.
        $fields['effective_preparation_time'] = $minutes > 0 ? $minutes : null;
        $fields['product_kind'] = $product->product_kind;
        return $fields;
    }
}
