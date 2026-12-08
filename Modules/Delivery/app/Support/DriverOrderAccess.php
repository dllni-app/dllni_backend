<?php

declare(strict_types=1);

namespace Modules\Delivery\Support;

use Modules\Delivery\Enums\DeliveryAssignmentAttemptStatus;
use Modules\Delivery\Enums\DeliveryDriverAvailabilityStatus;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryAssignmentAttempt;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;

final class DriverOrderAccess
{
    public static function isAssigned(DeliveryDriver $driver, DeliveryOrder $order): bool
    {
        return (int) $order->company_id === (int) $driver->company_id && (int) $order->driver_id === (int) $driver->id;
    }

    public static function canOperate(DeliveryDriver $driver, DeliveryOrder $order): bool
    {
        return DeliveryWorkEligibility::mayOperate($driver, $order);
    }

    public static function latestAttempt(DeliveryDriver $driver, DeliveryOrder $order): ?DeliveryAssignmentAttempt
    {
        if ((int) $order->company_id !== (int) $driver->company_id) {
            return null;
        }

        return $order->assignmentAttempts()->where('driver_id', $driver->id)->latest('id')->first();
    }

    public static function isLiveOffer(DeliveryDriver $driver, DeliveryOrder $order, ?DeliveryAssignmentAttempt $attempt): bool
    {
        return (int) $order->company_id === (int) $driver->company_id
            && DeliveryWorkEligibility::mayReceiveWork($driver->company)
            && $driver->is_active && $driver->user?->is_active && ! $driver->is_suspended
            && $driver->availability_status === DeliveryDriverAvailabilityStatus::Available->value
            && $order->driver_id === null && $order->status === DeliveryOrderStatus::Offered->value
            && $attempt?->status === DeliveryAssignmentAttemptStatus::Open->value
            && $attempt->expires_at?->isFuture() === true
            && app(\Modules\Delivery\Services\DeliveryOrderService::class)->canDispatchSource($order);
    }
}
