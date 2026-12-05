<?php

declare(strict_types=1);

namespace Modules\Delivery\Http\Controllers\API\Driver;

use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\Delivery\Http\Requests\Driver\DriverAvailabilityRequest;
use Modules\Delivery\Http\Resources\DeliveryDriverResource;
use Modules\Delivery\Services\DriverManagementService;

final class DriverAvailabilityController
{
    public function __invoke(DriverAvailabilityRequest $request): JsonResponse
    {
        $driver = $request->attributes->get('deliveryDriver');
        try {
            $driver = app(DriverManagementService::class)->updateAvailability($driver, $request->validated('availabilityStatus'));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['data' => DeliveryDriverResource::make($driver->fresh())]);
    }
}
