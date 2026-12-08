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
                foreach (self::attentionScopes() as $scope) {
                    $attention->orWhere($scope);
                }
            }),
            'assigned' => $query->activeAssignment(),
            'custody' => DeliveryOperationalAttention::outstandingCustody($query),
            'active' => $query->whereIn('status', [...self::prePickupStatuses(), DeliveryOrderStatus::PickedUp->value, DeliveryOrderStatus::ReturningToMerchant->value]),
            'completed_today' => $query->where('status', DeliveryOrderStatus::Completed->value)->where('completed_at', '>=', today())->where('completed_at', '<', today()->addDay()),
            'completed' => $query->whereIn('status', [DeliveryOrderStatus::Delivered->value, DeliveryOrderStatus::Completed->value]),
            'closed' => $query->whereIn('status', [DeliveryOrderStatus::Cancelled->value, DeliveryOrderStatus::Rejected->value, DeliveryOrderStatus::ReturnedToMerchant->value]),
            'history' => $query->whereIn('status', [DeliveryOrderStatus::Delivered->value, DeliveryOrderStatus::Completed->value, DeliveryOrderStatus::Cancelled->value, DeliveryOrderStatus::Rejected->value, DeliveryOrderStatus::ReturnedToMerchant->value]),
            default => isset(self::attentionScopes()[$bucket]) ? self::attentionScopes()[$bucket]($query) : $query,
        };
    }

    public static function attentionOptions(): array
    {
        return collect(array_keys(self::attentionScopes()))
            ->mapWithKeys(fn (string $key): array => [$key => __('delivery_company.workspace.'.$key)])->all();
    }

    private static function prePickupStatuses(): array
    {
        return [DeliveryOrderStatus::New->value, DeliveryOrderStatus::WaitingMerchantReady->value, DeliveryOrderStatus::SearchingForDriver->value, DeliveryOrderStatus::Dispatching->value, DeliveryOrderStatus::Offered->value, DeliveryOrderStatus::Accepted->value, DeliveryOrderStatus::InProgress->value];
    }

    /** The order is also the priority used by the attention queue. */
    private static function attentionScopes(): array
    {
        return [
            'custody_escalation' => fn (Builder $q) => DeliveryOperationalAttention::unsafeCustody($q),
            'return_in_progress' => fn (Builder $q) => $q->where('status', DeliveryOrderStatus::ReturningToMerchant->value),
            'dispatch_stopped' => fn (Builder $q) => $q->where('status', DeliveryOrderStatus::Stopped->value),
            'offer_stalled' => fn (Builder $q) => DeliveryOperationalAttention::expiredOffer($q),
            'stale_driver' => fn (Builder $q) => DeliveryOperationalAttention::staleAssignment($q),
            'preparation_overdue' => fn (Builder $q) => $q->whereIn('status', self::prePickupStatuses())->whereNull('merchant_ready_at')->whereNotNull('estimated_ready_at')->where('estimated_ready_at', '<', now()),
        ];
    }

    /** Project the same predicates used by the attention filter in one SQL query. */
    public static function withAttentionReason(Builder $query, ?int $companyId): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('delivery_orders.*');
        }
        $cases = [];
        $bindings = [];
        foreach (array_values(self::attentionScopes()) as $index => $scope) {
            $matching = DeliveryOrder::query()->when($companyId !== null, fn (Builder $q) => $q->where('company_id', $companyId))->select('delivery_orders.id');
            $scope($matching);
            $cases[] = 'when delivery_orders.id in ('.$matching->toSql().') then '.($index + 1);
            array_push($bindings, ...$matching->getBindings());
        }
        return $query->selectRaw('case '.implode(' ', $cases).' else 0 end as attention_priority', $bindings);
    }

    public static function reason(DeliveryOrder $order): ?string
    {
        $priority = $order->getAttributes()['attention_priority'] ?? null;
        if ($priority === null) {
            $priority = self::withAttentionReason(DeliveryOrder::query()->whereKey($order->id), (int) $order->company_id)->first()?->getAttribute('attention_priority');
        }
        $key = array_keys(self::attentionScopes())[(int) $priority - 1] ?? null;
        return $key === null ? null : __('delivery_company.workspace.'.$key);
    }

    /** All existing attention predicates for the detail screen, not a new severity policy. */
    public static function reasons(DeliveryOrder $order): array
    {
        $reasons = [];
        foreach (self::attentionScopes() as $key => $scope) {
            if ($scope(DeliveryOrder::query()->whereKey($order->id))->exists()) {
                $reasons[] = __('delivery_company.workspace.'.$key);
            }
        }
        return $reasons;
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'completed', 'delivered' => 'success',
            'stopped', 'returning_to_merchant', 'returned_to_merchant' => 'warning',
            'cancelled', 'rejected' => 'danger',
            'accepted', 'in_progress', 'picked_up' => 'info',
            default => 'gray',
        };
    }

    public static function merchantReference(DeliveryOrder $order): ?string
    {
        return in_array($order->source_type, ['restaurant_order', 'supermarket_order'], true)
            ? data_get($order->source, 'order_number') : null;
    }
}
