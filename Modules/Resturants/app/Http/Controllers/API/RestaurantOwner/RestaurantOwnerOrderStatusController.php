<?php

declare(strict_types=1);

namespace Modules\Resturants\Http\Controllers\API\RestaurantOwner;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Delivery\Services\MerchantOrderDeliveryService;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Http\Requests\RestaurantOwner\OwnerOrderStatusRequest;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Services\OrderService;
use Modules\Resturants\Services\RestaurantOrderNotificationService;
use Modules\Resturants\Support\RestaurantOwnerContext;
use Modules\Resturants\Support\RestaurantOwnerOrderPayload;
use Spatie\Activitylog\Facades\Activity;

final class RestaurantOwnerOrderStatusController
{
    /** @throws ValidationException */
    public function __invoke(
        OwnerOrderStatusRequest $request,
        Order $order,
        RestaurantOwnerContext $context,
        RestaurantOwnerOrderPayload $payload,
        RestaurantOrderNotificationService $notifications,
        MerchantOrderDeliveryService $merchantDelivery,
        OrderService $orders,
    ): JsonResponse {
        $context->ensureOwnedOrder($order);

        $validated = $request->validated();
        $currentStatus = $this->statusValue($order->status);
        $nextStatus = (string) $validated['status'];

        if ($currentStatus === $nextStatus) {
            return $this->response($order, $payload, 'Order status is already up to date.');
        }

        if (! in_array($nextStatus, $this->allowedNextStatuses($currentStatus, $order), true)) {
            throw ValidationException::withMessages([
                'status' => "Cannot change restaurant order status from {$currentStatus} to {$nextStatus}.",
            ]);
        }

        if ($nextStatus === OrderStatus::Accepted->value) {
            // Keep every restaurant acceptance path behind the same row-locking
            // service and merchant-delivery coordinator.
            $order = $orders->accept(
                order: $order,
                preparationMinutes: array_key_exists('preparationTimeMinutes', $validated)
                    ? $validated['preparationTimeMinutes']
                    : null,
                assignedStaffId: null,
                kitchenNotes: null,
            );
        } elseif ($nextStatus === OrderStatus::Cancelled->value) {
            $order = $orders->cancelByMerchant($order, $validated['reason'] ?? 'owner_cancelled',
                $validated['customerMessage'] ?? 'Cancelled by restaurant owner');
        } else {
            $update = ['status' => $nextStatus];
            $now = now();

            match ($nextStatus) {
                OrderStatus::Preparing->value => $update += ['preparing_at' => $order->preparing_at ?? $now],
                OrderStatus::ReadyForPickup->value => $update += ['ready_for_pickup_at' => $order->ready_for_pickup_at ?? $now],
                OrderStatus::PickedUp->value => $update += ['picked_up_at' => $order->picked_up_at ?? $now],
                OrderStatus::Completed->value => $update += ['completed_at' => $order->completed_at ?? $now],
                OrderStatus::Cancelled->value => $update += [
                    'cancelled_at' => $order->cancelled_at ?? $now,
                    'cancellation_reason_code' => $validated['reason'] ?? 'owner_cancelled',
                    'cancellation_reason' => $validated['customerMessage'] ?? 'Cancelled by restaurant owner',
                ],
                default => null,
            };

            $order = DB::transaction(function () use ($order, $currentStatus, $nextStatus, $update, $context): Order {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                $context->ensureOwnedOrder($locked);
                if ($this->statusValue($locked->status) === $nextStatus) {
                    return $locked;
                }
                if ($this->statusValue($locked->status) !== $currentStatus ||
                    ! in_array($nextStatus, $this->allowedNextStatuses($currentStatus, $locked), true)) {
                    throw ValidationException::withMessages(['status' => 'Order status changed. Refresh and try again.']);
                }
                $locked->update($update);
                $locked->orderStatusLogs()->create([
                    'from_status' => $currentStatus,
                    'to_status' => $nextStatus,
                ]);

                return $locked;
            });

            match ($nextStatus) {
                OrderStatus::Preparing->value => $merchantDelivery->statusUpdated($order->fresh()),
                OrderStatus::ReadyForPickup->value => $merchantDelivery->ready($order->fresh()),
                OrderStatus::Cancelled->value => $merchantDelivery->cancelled(
                    $order->fresh(),
                    (string) ($order->cancellation_reason ?? 'Cancelled by restaurant owner'),
                    auth()->id(),
                ),
                default => null,
            };
        }

        Activity::causedBy(auth()->user())
            ->performedOn($order)
            ->inLog('orders')
            ->withProperties([
                'restaurant_id' => (int) $order->restaurant_id,
                'order_id' => (int) $order->id,
                'from_status' => $currentStatus,
                'to_status' => $nextStatus,
            ])
            ->log("غيّر حالة الطلب رقم #{$order->order_number} من {$currentStatus} إلى {$nextStatus}");

        $notifications->notifyStatusChanged($order->refresh(), $currentStatus, $nextStatus, 'owner');

        return $this->response($order, $payload, 'Order status updated successfully.');
    }

    /** @return list<string> */
    private function allowedNextStatuses(string $currentStatus, Order $order): array
    {
        return match ($currentStatus) {
            OrderStatus::Pending->value => [OrderStatus::Accepted->value, OrderStatus::Cancelled->value],
            OrderStatus::Accepted->value => [OrderStatus::Preparing->value, OrderStatus::Cancelled->value],
            OrderStatus::Preparing->value => [OrderStatus::ReadyForPickup->value, OrderStatus::Cancelled->value],
            OrderStatus::ReadyForPickup->value => ($order->order_type?->value ?? $order->order_type) === 'delivery'
                ? []
                : [OrderStatus::Completed->value],
            default => [],
        };
    }

    private function statusValue(mixed $status): string
    {
        return $status instanceof OrderStatus ? $status->value : (string) $status;
    }

    private function response(Order $order, RestaurantOwnerOrderPayload $payload, string $message): JsonResponse
    {
        $order->refresh()->load([
            'user.addresses',
            'userAddress',
            'restaurant',
            'orderItems.product',
            'orderStatusLogs',
            'promoCode',
            'assignedStaff',
            'disputes',
        ]);

        return response()->json([
            'data' => $payload->build($order),
            'message' => $message,
        ]);
    }
}
