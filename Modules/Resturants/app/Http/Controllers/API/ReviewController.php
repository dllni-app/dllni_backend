<?php

declare(strict_types=1);

namespace Modules\Resturants\Http\Controllers\API;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Resturants\Http\Requests\ReviewRequests\ReviewFilterRequest;
use Modules\Resturants\Http\Resources\ReviewResource;
use Modules\Resturants\Models\Review;
use Modules\Resturants\Support\RestaurantOwnerContext;

final class ReviewController
{
    public function index(ReviewFilterRequest $request, RestaurantOwnerContext $context): AnonymousResourceCollection
    {
        $reviews = Review::getQuery()
            ->where('restaurant_id', $context->restaurantId())
            ->with(['user', 'order', 'restaurant'])
            ->paginate($request->get('perPage', 10));

        return ReviewResource::collection($reviews);
    }

    public function show(Review $review, RestaurantOwnerContext $context): ReviewResource
    {
        abort_unless((int) $review->restaurant_id === $context->restaurantId(), 403);
        $review->load(['user', 'order', 'restaurant']);

        return ReviewResource::make($review);
    }
}
