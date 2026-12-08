<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryOrder;

final class MerchantDeliveryLifecycleService
{
    public function __construct(
        private readonly DeliveryOrderService $deliveryOrders,
        private readonly DeliveryNotificationService $notifications,
    ) {}

    public function accepted(DeliveryOrder $deliveryOrder, string $merchantStatus, CarbonInterface $acceptedAt, ?int $preparationMinutes): DeliveryOrder
    {
        return DB::transaction(function () use ($deliveryOrder, $merchantStatus, $acceptedAt, $preparationMinutes): DeliveryOrder {
            $locked = DeliveryOrder::query()->lockForUpdate()->findOrFail($deliveryOrder->id);
            if ($locked->merchant_accepted_at !== null || $locked->merchant_ready_at !== null || ! in_array($locked->status, [DeliveryOrderStatus::New->value, DeliveryOrderStatus::WaitingMerchantReady->value, DeliveryOrderStatus::Stopped->value], true)) {
                return $locked;
            }
            $locked->forceFill([
                'merchant_status' => $merchantStatus,
                'merchant_accepted_at' => $acceptedAt,
                'estimated_preparation_minutes' => $preparationMinutes,
                'estimated_ready_at' => $preparationMinutes !== null ? $acceptedAt->copy()->addMinutes($preparationMinutes) : null,
            ])->save();

            // Start courier search only when the merchant marks the order ready.
            return $locked->fresh();
        });
    }

    public function preparationUpdated(DeliveryOrder $deliveryOrder, string $merchantStatus, ?int $preparationMinutes): DeliveryOrder
    {
        $deliveryOrder->forceFill([
            'merchant_status' => $merchantStatus,
            'estimated_preparation_minutes' => $preparationMinutes,
        ])->save();

        $updated = $deliveryOrder->fresh(['driver.user']);
        if ($updated->driver_id !== null) {
            $this->notifications->notifyMerchantPreparationUpdated($updated);
        }

        return $updated;
    }

    public function ready(DeliveryOrder $deliveryOrder, string $merchantStatus, CarbonInterface $readyAt): DeliveryOrder
    {
        $deliveryOrder->forceFill([
            'merchant_status' => $merchantStatus,
            'merchant_ready_at' => $readyAt,
        ])->save();

        $updated = $deliveryOrder->fresh(['driver.user']);
        if ($updated->driver_id !== null) {
            $this->notifications->notifyMerchantReady($updated);

            return $updated;
        }

        return match (DeliveryOrderStatus::tryFrom((string) $updated->status)) {
            DeliveryOrderStatus::Stopped => $this->deliveryOrders->canRetryDispatch($updated) ? $this->deliveryOrders->retryDispatch($updated) : $updated,
            DeliveryOrderStatus::WaitingMerchantReady => $this->deliveryOrders->startDispatch($updated, 'Merchant marked order ready; driver search started.'),
            default => $updated,
        };
    }

    public function cancelled(DeliveryOrder $deliveryOrder, string $reason, ?int $cancelledByUserId = null): DeliveryOrder
    {
        $deliveryOrder->forceFill(['merchant_status' => 'cancelled'])->save();

        return $this->deliveryOrders->cancel($deliveryOrder, $reason, $cancelledByUserId);
    }
}
