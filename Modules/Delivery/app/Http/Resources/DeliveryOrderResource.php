<?php

declare(strict_types=1);

namespace Modules\Delivery\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Support\DeliveryPresentation;
use Modules\Delivery\Support\DriverOrderAccess;
use Modules\Delivery\Support\MerchantPreparationPayload;

final class DeliveryOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var DeliveryOrder $order */
        $order = $this->resource;
        $viewer = $request->attributes->get('deliveryDriver');
        $driverViewer = $viewer instanceof DeliveryDriver;
        $canOperate = $driverViewer && DriverOrderAccess::canOperate($viewer, $order);
        $liveOffer = $driverViewer && DriverOrderAccess::isLiveOffer($viewer, $order, DriverOrderAccess::latestAttempt($viewer, $order));
        $customerVisible = ! $driverViewer || $canOperate;
        $routeVisible = $customerVisible || $liveOffer;
        $tracking = $routeVisible ? DeliveryPresentation::orderTracking($order) : null;

        return [
            'id' => $this->id,
            'customerPayment' => $customerVisible ? \App\Services\Payments\OperationalCustomerPayment::delivery($order) : null,
            'orderNumber' => $this->order_number,
            'companyId' => $this->company_id,
            'company' => $this->whenLoaded('company', fn () => [
                'id' => $this->company->id,
                'name' => $this->company->name,
                'phone' => $this->company->phone ?? null,
                'email' => $this->company->email ?? null,
            ]),
            'driverId' => ! $driverViewer || $canOperate ? $this->driver_id : null,
            'driver' => $this->whenLoaded('driver', fn () => (! $driverViewer || $canOperate) && $order->driver_id !== null && $order->driver?->exists
                ? new DeliveryDriverResource($order->driver, DeliveryPresentation::hasActiveDriverAssignment($order))
                : null),
            'sourceType' => $this->source_type,
            'sourceId' => $this->source_id,
            'status' => $this->status,
            'statusLabelAr' => DeliveryPresentation::statusLabelAr((string) $this->status),
            'merchantPreparation' => $routeVisible && (! $driverViewer || in_array($order->source_type, ['restaurant_order', 'supermarket_order'], true)) ? MerchantPreparationPayload::forOrder($order) : null,
            'canOperate' => $this->when($driverViewer, $canOperate),
            'completionOnly' => $this->when($driverViewer, fn () => \Modules\Delivery\Support\DeliveryWorkEligibility::completionOnly($viewer)),
            'arrived_pickup' => $canOperate && $order->currentAssignmentActionAt('ARRIVED_PICKUP') !== null,
            'arrived_dropoff' => $canOperate && $order->currentAssignmentActionAt('ARRIVED_DROPOFF') !== null,
            'routeVisible' => $this->when($driverViewer, $routeVisible),
            'customerName' => $customerVisible ? $this->customer_name : null,
            'customerPhone' => $customerVisible ? $this->customer_phone : null,
            'customerNotes' => $customerVisible ? $this->customer_notes : null,
            'pickupAddress' => $routeVisible ? $this->pickup_address : null,
            'pickupLatitude' => $routeVisible ? (float) $this->pickup_latitude : null,
            'pickupLongitude' => $routeVisible ? (float) $this->pickup_longitude : null,
            'dropoffAddress' => $routeVisible ? $this->dropoff_address : null,
            'dropoffLatitude' => $routeVisible ? (float) $this->dropoff_latitude : null,
            'dropoffLongitude' => $routeVisible ? (float) $this->dropoff_longitude : null,
            'distanceKm' => (float) $this->distance_km,
            'deliveryFee' => (float) $this->delivery_fee,
            'currency' => $this->currency,
            'acceptedAt' => $this->accepted_at?->toIso8601String(),
            'startedAt' => $this->started_at?->toIso8601String(),
            'pickedUpAt' => $this->picked_up_at?->toIso8601String(),
            'deliveredAt' => $this->delivered_at?->toIso8601String(),
            'completedAt' => $this->completed_at?->toIso8601String(),
            'stoppedAt' => $this->stopped_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            'deliveryFailedAt' => $this->delivery_failed_at?->toIso8601String(),
            'returnedToMerchantAt' => $this->returned_to_merchant_at?->toIso8601String(),
            'stopReason' => $customerVisible ? $this->stop_reason : null,
            'cancelReason' => $customerVisible ? $this->cancel_reason : null,
            'deliveryFailureCode' => $this->delivery_failure_code,
            'deliveryFailureReason' => $customerVisible ? $this->delivery_failure_reason : null,
            'timeline' => $tracking['timeline'] ?? [],
            'tracking' => $tracking,
            'events' => ! $customerVisible ? [] : ($driverViewer && $order->relationLoaded('events')
                ? DeliveryOrderEventResource::collection($order->events->filter(fn ($event) => $event->created_at >= $order->accepted_at && ($event->actor_type !== 'delivery_driver' || (int) $event->actor_id === (int) $viewer->id))->values())
                : DeliveryOrderEventResource::collection($this->whenLoaded('events'))),
            'createdByUserId' => $driverViewer ? null : $this->created_by_user_id,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
