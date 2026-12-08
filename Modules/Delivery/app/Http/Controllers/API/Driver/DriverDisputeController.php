<?php

declare(strict_types=1);

namespace Modules\Delivery\Http\Controllers\API\Driver;

use App\Models\Dispute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Delivery\Http\Resources\DeliveryDisputeResource;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Support\DeliveryDisputeVisibility;

final class DriverDisputeController
{
    public function __invoke(Request $request): AnonymousResourceCollection
    {
        /** @var DeliveryDriver $driver */
        $driver = $request->attributes->get('deliveryDriver');

        $query = DeliveryDisputeVisibility::forDriver(Dispute::query(), $driver);
        $disputes = (clone $query)
            ->with(['booking', 'trustLogs' => fn ($logs) => $logs->where('driver_id', $driver->id)])
            ->latest('id')
            ->paginate(max(1, min(50, $request->integer('perPage', 10))));

        // Summarize exactly the visible records, not the mutable trust counter.
        $openCount = (clone $query)->whereIn('status', ['open', 'under_review'])->count();
        $totalCount = (int) $disputes->total();

        return DeliveryDisputeResource::collection($disputes)->additional([
            'summary' => [
                'openCount' => $openCount,
                'resolvedCount' => max($totalCount - $openCount, 0),
                'totalCount' => $totalCount,
            ],
        ]);
    }
}
