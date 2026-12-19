<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Modules\Supermarket\Http\Resources\SmOrderResource;
use Modules\User\Http\Requests\UserSupermarketOrderStoreRequest;
use Modules\User\Services\UserSupermarketCheckoutPipelineService;

final class UserSupermarketOrderStoreController
{
    public function __construct(
        private readonly UserSupermarketCheckoutPipelineService $checkout,
    ) {}

    public function __invoke(UserSupermarketOrderStoreRequest $request, int $cartId): JsonResponse
    {
        app(\App\Services\Fines\CustomerFineService::class)->assertDirectOrderAllowed((int) $request->user()->id);
        $order = $this->checkout->place(
            userId: (int) $request->user()->id,
            cartId: $cartId,
            fulfillmentType: (string) $request->string('fulfillmentType'),
            receiveMode: (string) $request->string('receiveMode'),
            scheduledAt: $request->input('scheduledAt'),
            couponCode: $request->input('couponCode'),
            note: $request->input('note'),
            addressId: $request->integer('addressId') ?: null,
            idempotencyKey: $request->header('Idempotency-Key') ?: null,
            quoteId: $request->input('quoteId'),
        );

        return response()->json([
            'data' => SmOrderResource::make($order),
        ], 201);
    }
}
