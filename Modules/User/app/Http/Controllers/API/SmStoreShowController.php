<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Resturants\Models\Favorite;
use Modules\Supermarket\Models\SmProduct;
use Modules\Supermarket\Models\SmStore;
use Modules\User\Http\Resources\UserSupermarketStoreResource;
use Modules\User\Services\UserSupermarketCartService;

final class SmStoreShowController
{
    public function __construct(
        private readonly UserSupermarketCartService $carts,
    ) {}

    public function __invoke(Request $request, int $store): JsonResponse
    {
        $now = CarbonImmutable::now();

        $model = SmStore::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->whereNull('suspension_until')
                ->orWhere('suspension_until', '<=', $now))
            ->with([
                'highestDiscountOffer',
                'storeHours',
                'categories' => fn ($query) => $query
                    ->where('is_active', true)
                    ->withCount(['products' => fn ($products) => $products
                        ->where('store_id', $store)
                        ->where('is_available', true)])
                    ->with(['products' => fn ($products) => $products
                        ->where('store_id', $store)
                        ->where('is_available', true)
                        ->latest('id')
                        ->limit(4)
                        ->with(['category', 'media', 'masterProduct.media', 'offerProducts.offer'])])
                    ->orderBy('sort_order')
                    ->orderBy('name'),
                'offers' => fn ($query) => \Modules\User\Services\SupermarketPromotionCatalog::constrain($query, request()->boolean('includeUpcoming')),
                'coupons' => fn ($query) => $query
                    ->where('is_active', true)
                    ->where(fn ($validity) => $validity->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                    ->where(fn ($validity) => $validity->whereNull('ends_at')->orWhere('ends_at', '>=', $now)),
            ])
            ->findOrFail($store);

        // Keep the existing flat store.products response, but bound its
        // previews per active department instead of across the entire store.
        $model->setRelation('products', $model->categories
            ->flatMap(fn ($category) => $category->products)
            ->values());

        $cartPayload = null;
        $user = $request->user('sanctum');
        if ($user !== null) {
            $isFavorited = Favorite::query()
                ->where('user_id', $user->id)
                ->where('favorable_type', SmStore::class)
                ->where('favorable_id', $model->id)
                ->exists();

            $model->setAttribute('isFavoritedByUser', $isFavorited);

            $products = $model->products;
            if ($products->isNotEmpty()) {
                $favoriteType = $products->first()?->getMorphClass();

                $favoritedProductIds = is_string($favoriteType) && $favoriteType !== ''
                    ? Favorite::query()
                        ->where('user_id', $user->id)
                        ->where('favorable_type', $favoriteType)
                        ->whereIn('favorable_id', $products->pluck('id')->all())
                        ->pluck('favorable_id')
                        ->flip()
                    : collect();

                $products->each(function (SmProduct $product) use ($favoritedProductIds): void {
                    $product->setAttribute('isFavoritedByUser', $favoritedProductIds->has($product->id));
                });
            }

            $cartPayload = $this->carts->showForStore((int) $user->id, (int) $model->id);
            $model->setAttribute('cartPayload', $cartPayload);
        } else {
            $model->setAttribute('isFavoritedByUser', false);
            $model->setAttribute('cartPayload', null);
            $model->products->each(fn (SmProduct $product) => $product->setAttribute('isFavoritedByUser', false));
        }

        return response()->json([
            'store' => UserSupermarketStoreResource::make($model),
            'cart' => $cartPayload,
        ]);
    }
}
