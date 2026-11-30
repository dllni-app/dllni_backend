<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\User\Http\Requests\UserCommerceCheckoutQuoteRequest;
use Modules\User\Services\RestaurantGroupOrderService;

final class RestaurantGroupOrderCheckoutQuoteController
{
    public function __invoke(Request $request, int $groupOrder, RestaurantGroupOrderService $groups): JsonResponse
    {
        $rules = (new UserCommerceCheckoutQuoteRequest)->rules();
        unset($rules['section'], $rules['cartId']);
        $request->validate($rules);

        return response()->json(['data' => $groups->reviewCheckout($groupOrder, (int) $request->user()->id, [
            'fulfillmentType' => (string) $request->string('fulfillmentType'),
            'receiveMode' => (string) $request->string('receiveMode'),
            'scheduledAt' => $request->input('scheduledAt'),
            'couponCode' => $request->input('couponCode'),
            'note' => $request->input('note'),
            'addressId' => $request->integer('addressId') ?: null,
        ])], 201);
    }
}
