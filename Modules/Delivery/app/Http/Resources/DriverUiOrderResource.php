<?php

declare(strict_types=1);

namespace Modules\Delivery\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Support\DriverOrderAccess;
use Modules\Delivery\Support\MerchantPreparationPayload;

final class DriverUiOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $driver = $request->attributes->get('deliveryDriver');
        $assigned = $driver instanceof DeliveryDriver && DriverOrderAccess::canOperate($driver, $this->resource);
        $attempt = $driver instanceof DeliveryDriver ? DriverOrderAccess::latestAttempt($driver, $this->resource) : null;
        $liveOffer = $driver instanceof DeliveryDriver && DriverOrderAccess::isLiveOffer($driver, $this->resource, $attempt);
        $routeVisible = $assigned || $liveOffer;
        $ownAssignment = $driver instanceof DeliveryDriver && DriverOrderAccess::isAssigned($driver, $this->resource);
        $attemptStatus = $attempt?->status;
        if ($attemptStatus === 'accepted' && ! $ownAssignment) {
            $attemptStatus = 'unavailable';
        }
        if ($attemptStatus === 'open' && ! $liveOffer) {
            $attemptStatus = $attempt->expires_at?->isFuture() === true ? 'unavailable' : 'timed_out';
        }
        $arrivedPickup = $assigned && $this->resource->currentAssignmentActionAt('ARRIVED_PICKUP') !== null;
        $arrivedDropoff = $assigned && $this->resource->currentAssignmentActionAt('ARRIVED_DROPOFF') !== null;
        $validPrePickup = $assigned && in_array($this->status, ['accepted', 'in_progress'], true)
            && app(\Modules\Delivery\Services\DeliveryOrderService::class)->canDispatchSource($this->resource);

        return [
            'order_id' => $this->order_number,
            'id' => $this->id,
            'customer_payment' => $assigned ? \App\Services\Payments\OperationalCustomerPayment::delivery($this->resource) : null,
            'status' => $this->status,
            'status_ui' => $routeVisible || $ownAssignment
                ? $this->statusToUi((string) $this->status) : mb_strtoupper((string) ($attemptStatus ?? 'unavailable')),
            'can_operate' => $assigned,
            'route_visible' => $routeVisible,
            'attempt_status' => $attemptStatus,
            'attempt_responded_at' => $attempt?->responded_at?->toIso8601String(),
            'customer_name' => $assigned ? $this->customer_name : null,
            'customer_phone' => $assigned ? $this->customer_phone : null,
            'pickup' => [
                'address' => $routeVisible ? $this->pickup_address : null,
                'lat' => $routeVisible ? (float) $this->pickup_latitude : null,
                'lng' => $routeVisible ? (float) $this->pickup_longitude : null,
            ],
            'dropoff' => [
                'address' => $routeVisible ? $this->dropoff_address : null,
                'lat' => $routeVisible ? (float) $this->dropoff_latitude : null,
                'lng' => $routeVisible ? (float) $this->dropoff_longitude : null,
            ],
            'distance_km' => (float) $this->distance_km,
            'delivery_fee' => (float) $this->delivery_fee,
            'currency' => $this->currency,
            'offer_expires_at' => $liveOffer ? $attempt->expires_at?->toIso8601String() : null,
            'status_timestamps' => [
                'accepted_at' => $ownAssignment ? $this->accepted_at?->toIso8601String() : null,
                'started_at' => $ownAssignment ? $this->started_at?->toIso8601String() : null,
                'picked_up_at' => $ownAssignment ? $this->picked_up_at?->toIso8601String() : null,
                'delivered_at' => $ownAssignment ? $this->delivered_at?->toIso8601String() : null,
                'completed_at' => $ownAssignment ? $this->completed_at?->toIso8601String() : null,
                'delivery_failed_at' => $ownAssignment ? $this->delivery_failed_at?->toIso8601String() : null,
                'returned_to_merchant_at' => $ownAssignment ? $this->returned_to_merchant_at?->toIso8601String() : null,
            ],
            'delivery_failure_code' => $ownAssignment ? $this->delivery_failure_code : null,
            'delivery_failure_reason' => $assigned ? $this->delivery_failure_reason : null,
            'merchant_preparation' => $routeVisible && in_array($this->source_type, ['restaurant_order', 'supermarket_order'], true) ? MerchantPreparationPayload::forOrder($this->resource) : null,
            'next_allowed_actions' => $assigned ? array_values(array_filter(
                $this->nextActions((string) $this->status, $arrivedPickup, $arrivedDropoff),
                fn (string $action): bool => match ($action) {
                    'GO_TO_PICKUP', 'ARRIVED_PICKUP' => $validPrePickup,
                    'PICKUP_CONFIRMED' => $this->merchant_ready_at !== null
                        && app(\Modules\Delivery\Services\DeliveryOrderService::class)->canPickupSource($this->resource),
                    default => true,
                },
            )) : [],
            'arrived_pickup' => $arrivedPickup,
            'arrived_dropoff' => $arrivedDropoff,
        ];
    }

    private function statusToUi(string $status): string
    {
        return match ($status) {
            DeliveryOrderStatus::Offered->value => 'WAITING_ACCEPTANCE',
            DeliveryOrderStatus::Accepted->value,
            DeliveryOrderStatus::InProgress->value,
            DeliveryOrderStatus::PickedUp->value,
            DeliveryOrderStatus::ReturningToMerchant->value => 'ACTIVE',
            DeliveryOrderStatus::Completed->value,
            DeliveryOrderStatus::Delivered->value,
            DeliveryOrderStatus::ReturnedToMerchant->value => 'COMPLETED',
            DeliveryOrderStatus::Rejected->value => 'REJECTED',
            default => mb_strtoupper($status),
        };
    }

    private function nextActions(string $status, bool $arrivedPickup, bool $arrivedDropoff): array
    {
        return match ($status) {
            DeliveryOrderStatus::Accepted->value => [
                'GO_TO_PICKUP',
                'ARRIVED_PICKUP',
                'PICKUP_CONFIRMED',
            ],
            DeliveryOrderStatus::InProgress->value => $arrivedPickup
                ? ['PICKUP_CONFIRMED']
                : ['ARRIVED_PICKUP', 'PICKUP_CONFIRMED'],
            DeliveryOrderStatus::PickedUp->value => $arrivedDropoff
                ? ['DELIVERED_CONFIRMED', 'DELIVERY_FAILED']
                : ['GO_TO_DELIVERY', 'ARRIVED_DROPOFF', 'DELIVERED_CONFIRMED', 'DELIVERY_FAILED'],
            DeliveryOrderStatus::ReturningToMerchant->value => ['RETURNED_TO_MERCHANT'],
            default => [],
        };
    }
}
