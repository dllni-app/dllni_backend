<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Enums\RestaurantDisputeStatus;
use Modules\Resturants\Models\Order;

final class RestaurantOrderAttention
{
    public static function active(Builder $query): Builder
    {
        return $query->whereIn('status', [
            OrderStatus::Pending->value, OrderStatus::Accepted->value,
            OrderStatus::Preparing->value, OrderStatus::ReadyForPickup->value,
            OrderStatus::PickedUp->value,
        ]);
    }

    public static function openDisputes(Builder $query): Builder
    {
        return $query->whereIn('status', [
            RestaurantDisputeStatus::Open->value, RestaurantDisputeStatus::UnderReview->value,
        ]);
    }

    public static function latePreparation(Builder $query): Builder
    {
        return $query->whereIn('status', [OrderStatus::Accepted->value, OrderStatus::Preparing->value])
            ->whereNotNull('estimated_ready_at')->where('estimated_ready_at', '<', now());
    }

    public static function deliveryIssue(Builder $query): Builder
    {
        return self::active($query)->whereHas('deliveryOrder', fn (Builder $delivery): Builder =>
            $delivery->whereIn('status', [DeliveryOrderStatus::Stopped->value, DeliveryOrderStatus::Cancelled->value]));
    }

    public static function query(Builder $query): Builder
    {
        return $query->where(fn (Builder $q): Builder => $q
            ->where(fn (Builder $late): Builder => self::latePreparation($late))
            ->orWhereHas('disputes', fn (Builder $disputes): Builder => self::openDisputes($disputes))
            ->orWhere(fn (Builder $delivery): Builder => self::deliveryIssue($delivery)));
    }

    public static function label(Order $order): ?string
    {
        if (in_array($order->status, [OrderStatus::Accepted, OrderStatus::Preparing], true)
            && $order->estimated_ready_at?->isPast()) {
            return 'تحضير متأخر';
        }

        if ($order->disputes->contains(fn ($dispute): bool => in_array($dispute->status,
            [RestaurantDisputeStatus::Open, RestaurantDisputeStatus::UnderReview], true))) {
            return 'نزاع مفتوح';
        }

        if (! in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled], true)
            && in_array($order->deliveryOrder?->status, [DeliveryOrderStatus::Stopped->value, DeliveryOrderStatus::Cancelled->value], true)) {
            return 'مشكلة توصيل';
        }

        return null;
    }
}
