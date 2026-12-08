<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;

final class DeliveryOrderSearch
{
    public static function reference(Builder $query, string $search): Builder
    {
        $search = '%'.mb_substr(trim($search), 0, 100).'%';
        return $query->where(fn (Builder $scope) => $scope
            ->where('delivery_orders.order_number', 'like', $search)
            ->orWhere('delivery_orders.customer_name', 'like', $search)
            ->orWhere('delivery_orders.customer_phone', 'like', $search)
            ->orWhereHasMorph('source', [Order::class, SmOrder::class],
                fn (Builder $source, string $type) => $source->where(fn (Builder $matches) => $matches
                    ->where('order_number', 'like', $search)
                    ->orWhereHas($type === Order::class ? 'restaurant' : 'store',
                        fn (Builder $merchant) => $merchant->where('name', 'like', $search)))));
    }

    public static function merchant(Builder $query, string $search): Builder
    {
        if (trim($search) === '') {
            return $query;
        }
        return $query->whereHasMorph('source', [Order::class, SmOrder::class],
            fn (Builder $source, string $type) => $source->whereHas($type === Order::class ? 'restaurant' : 'store',
                fn (Builder $merchant) => $merchant->where('name', 'like', '%'.mb_substr(trim($search), 0, 100).'%')));
    }

    public static function merchantName(DeliveryOrder $order): ?string
    {
        return match (true) {
            $order->source instanceof Order => $order->source->restaurant?->name,
            $order->source instanceof SmOrder => $order->source->store?->name,
            default => null,
        };
    }

    public static function createdPeriod(Builder $query, array $data): Builder
    {
        foreach (['from', 'through'] as $key) {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            abort_unless(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1, 422);
            [$year, $month, $day] = array_map('intval', explode('-', $value));
            abort_unless(checkdate($month, $day, $year), 422);
            $date = Carbon::createFromFormat('!Y-m-d', $value);
            abort_unless($date->format('Y-m-d') === $value, 422);
            $query->where('delivery_orders.created_at', $key === 'from' ? '>=' : '<', $key === 'from' ? $date : $date->addDay());
        }
        return $query;
    }

    /** Only the exact persisted delivery refund-review exception, not every payment state. */
    public static function refundReview(Builder $query): Builder
    {
        return $query->whereHasMorph('source', [Order::class, SmOrder::class],
            fn (Builder $source) => $source->whereIn('payment_checkout_id', DB::table('customer_payment_checkouts')
                ->where('exception_code', 'DELIVERY_CANCELLATION_REFUND_REVIEW')->select('id')));
    }
}
