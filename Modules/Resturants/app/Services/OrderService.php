<?php

declare(strict_types=1);

namespace Modules\Resturants\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryOrderCreationService;
use Modules\Delivery\Services\MerchantOrderDeliveryService;
use Modules\Resturants\Data\OrderData;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Support\RestaurantOwnerContext;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class OrderService
{
    public function __construct(
        private readonly RestaurantOrderNotificationService $notifications,
        private readonly MerchantOrderDeliveryService $merchantDelivery,
    ) {}

    public function store(OrderData $data): Order
    {
        $order = DB::transaction(static function () use ($data) {
            return Order::create($data->onlyModelAttributes());
        });

        $this->notifications->notifyCreated($order);

        return $order;
    }

    public function update(OrderData $data, Order $order): Order
    {
        $previousStatus = $order->status?->value ?? (string) $order->status;

        $updated = DB::transaction(static function () use ($data, $order) {
            tap($order)->update($data->onlyModelAttributes());

            return $order;
        });

        $nextStatus = $updated->status?->value ?? (string) $updated->status;
        $this->notifications->notifyStatusChanged($updated, $previousStatus, $nextStatus, 'owner');

        return $updated;
    }

    public function accept(Order $order, ?int $preparationMinutes, ?int $assignedStaffId, ?string $kitchenNotes): Order
    {
        $accepted = DB::transaction(function () use ($order, $preparationMinutes, $assignedStaffId, $kitchenNotes): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->status !== OrderStatus::Pending) {
                throw new InvalidArgumentException('Only pending restaurant orders can be accepted.');
            }

            app(RestaurantInventoryConsumptionService::class)->consume($lockedOrder);

            $acceptedAt = now();
            $lockedOrder->forceFill([
                'status' => OrderStatus::Accepted,
                'accepted_at' => $acceptedAt,
                'estimated_preparation_minutes' => $preparationMinutes,
                'estimated_ready_at' => $preparationMinutes !== null ? $acceptedAt->copy()->addMinutes($preparationMinutes) : null,
                'assigned_staff_id' => $assignedStaffId,
                'kitchen_notes' => $kitchenNotes,
            ])->save();

            $lockedOrder->orderStatusLogs()->create([
                'from_status' => OrderStatus::Pending->value,
                'to_status' => OrderStatus::Accepted->value,
            ]);

            return $lockedOrder->fresh();
        });

        $this->merchantDelivery->accepted($accepted);

        return $accepted->fresh();
    }

    /** Existing seller rejection authority, with an atomic exact refund intent for unfulfilled paid orders. */
    public function rejectPending(Order $order, string $reasonCode, string $reason): Order
    {
        return $this->cancelByMerchant($order, $reasonCode, $reason, true);
    }

    public function cancelByMerchant(Order $order, string $reasonCode, string $reason, bool $pendingOnly = false): Order
    {
        app(RestaurantOwnerContext::class)->ensureOwnedOrder($order);

        return DB::transaction(function () use ($order, $reasonCode, $reason, $pendingOnly): Order {
            // Preserve the delivery -> merchant-order lock order used by customer cancellation.
            $delivery = DeliveryOrder::query()->where('source_type', DeliveryOrderCreationService::SOURCE_RESTAURANT_ORDER)
                ->where('source_id', $order->id)->lockForUpdate()->first();
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            app(RestaurantOwnerContext::class)->ensureOwnedOrder($locked);
            $allowed = $pendingOnly ? [OrderStatus::Pending] : [OrderStatus::Pending, OrderStatus::Accepted, OrderStatus::Preparing];
            if (! in_array($locked->status, $allowed, true)) {
                throw ValidationException::withMessages(['order' => 'Only pending restaurant orders can be rejected from this endpoint.']);
            }
            if ($locked->payment_checkout_id !== null) {
                if ($locked->picked_up_at !== null || ($delivery !== null && in_array((string) $delivery->status, [
                    DeliveryOrderStatus::PickedUp->value, DeliveryOrderStatus::ReturningToMerchant->value,
                    DeliveryOrderStatus::ReturnedToMerchant->value, DeliveryOrderStatus::Delivered->value,
                    DeliveryOrderStatus::Completed->value, DeliveryOrderStatus::Cancelled->value,
                ], true))) {
                    throw new ConflictHttpException('PAYMENT_CANCELLATION_REFUND_REVIEW_REQUIRED');
                }
                app(\Modules\User\Services\CommercePaymentRefunds::class)->reserveCancellation(
                    $locked, $locked->status === OrderStatus::Pending ? 'merchant_rejected_pending' : 'merchant_cancelled',
                );
            }
            $previousStatus = $locked->status->value;
            $locked->update([
                'status' => OrderStatus::Cancelled, 'cancelled_at' => now(),
                'cancellation_reason_code' => $reasonCode, 'cancellation_reason' => $reason,
            ]);
            $locked->orderStatusLogs()->create([
                'from_status' => $previousStatus,
                'to_status' => OrderStatus::Cancelled->value,
                'note' => $reason,
            ]);
            $this->merchantDelivery->cancelled($locked, $reason, auth()->id());
            app(\App\Services\Fines\CustomerFineService::class)->restoreDeferral('restaurant', (int) $locked->id);

            return $locked->fresh();
        }, 3);
    }

    public function updatePreparationEstimate(Order $order, ?int $preparationMinutes): Order
    {
        $updated = DB::transaction(function () use ($order, $preparationMinutes): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($lockedOrder->status, [OrderStatus::Accepted, OrderStatus::Preparing], true)) {
                throw new InvalidArgumentException('Preparation estimates can only be changed while accepted or preparing.');
            }

            $lockedOrder->forceFill([
                'estimated_preparation_minutes' => $preparationMinutes,
                'estimated_ready_at' => $preparationMinutes !== null ? now()->addMinutes($preparationMinutes) : null,
            ])->save();

            return $lockedOrder->fresh();
        });

        $this->merchantDelivery->preparationUpdated($updated);

        return $updated->fresh();
    }
}
