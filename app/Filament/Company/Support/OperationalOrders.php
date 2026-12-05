<?php

declare(strict_types=1);

namespace App\Filament\Company\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Support\DeliveryOperationalAttention;

final class OperationalOrders
{
    public static function query(Builder $query, string $bucket): Builder
    {
        return match ($bucket) {
            'attention' => $query->where(function (Builder $attention): void {
                $attention->whereIn('status', [DeliveryOrderStatus::Stopped->value, DeliveryOrderStatus::ReturningToMerchant->value])
                    ->orWhere(fn (Builder $stale) => DeliveryOperationalAttention::staleAssignment($stale))
                    ->orWhere(fn (Builder $expired) => DeliveryOperationalAttention::expiredOffer($expired))
                    ->orWhere(fn (Builder $unsafe) => DeliveryOperationalAttention::unsafeCustody($unsafe))
                    ->orWhere(fn (Builder $late) => $late->whereIn('status', self::prePickupStatuses())->whereNull('merchant_ready_at')->whereNotNull('estimated_ready_at')->where('estimated_ready_at', '<', now()));
            }),
            'active' => $query->whereIn('status', [...self::prePickupStatuses(), DeliveryOrderStatus::PickedUp->value, DeliveryOrderStatus::ReturningToMerchant->value]),
            'completed_today' => $query->where('status', DeliveryOrderStatus::Completed->value)->where('completed_at', '>=', today())->where('completed_at', '<', today()->addDay()),
            'completed' => $query->whereIn('status', [DeliveryOrderStatus::Delivered->value, DeliveryOrderStatus::Completed->value]),
            'closed' => $query->whereIn('status', [DeliveryOrderStatus::Cancelled->value, DeliveryOrderStatus::Rejected->value, DeliveryOrderStatus::ReturnedToMerchant->value]),
            default => $query,
        };
    }

    private static function prePickupStatuses(): array
    {
        return [DeliveryOrderStatus::New->value, DeliveryOrderStatus::WaitingMerchantReady->value, DeliveryOrderStatus::SearchingForDriver->value, DeliveryOrderStatus::Dispatching->value, DeliveryOrderStatus::Offered->value, DeliveryOrderStatus::Accepted->value, DeliveryOrderStatus::InProgress->value];
    }

    public static function reason(DeliveryOrder $order): ?string
    {
        if (DeliveryOperationalAttention::unsafeCustody(DeliveryOrder::query()->whereKey($order->id))->exists()) {
            return __('delivery_company.workspace.custody_escalation');
        }
        if (DeliveryOperationalAttention::expiredOffer(DeliveryOrder::query()->whereKey($order->id))->exists()) {
            return __('delivery_company.workspace.offer_stalled');
        }
        if ($order->status === DeliveryOrderStatus::Stopped->value) {
            return __('delivery_company.workspace.dispatch_stopped');
        }
        if ($order->status === DeliveryOrderStatus::ReturningToMerchant->value) {
            return __('delivery_company.workspace.return_in_progress');
        }
        if ($order->driver_id !== null && in_array($order->status, DeliveryOrder::activeAssignmentStatuses(), true)
            && ($order->driver?->last_seen_at === null || $order->driver->last_seen_at->lte(now()->subMinutes(15))
                || $order->driver?->latestLocation?->recorded_at === null || $order->driver->latestLocation->recorded_at->lte(now()->subMinutes(15)))) {
            return __('delivery_company.workspace.stale_driver');
        }
        if (in_array($order->status, self::prePickupStatuses(), true) && $order->merchant_ready_at === null && $order->estimated_ready_at?->isPast()) {
            return __('delivery_company.workspace.preparation_overdue');
        }

        return null;
    }
}
