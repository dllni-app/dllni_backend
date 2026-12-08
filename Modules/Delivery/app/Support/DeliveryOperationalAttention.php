<?php

declare(strict_types=1);

namespace Modules\Delivery\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryOrder;

final class DeliveryOperationalAttention
{
    public static function staleAssignment(Builder $query): Builder
    {
        $cutoff = now()->subMinutes(15);
        return $query->activeAssignment()->where(function (Builder $q) use ($cutoff): void {
            $q->whereDoesntHave('driver')->orWhereHas('driver', function (Builder $driver) use ($cutoff): void {
                $driver->whereNull('last_seen_at')->orWhere('last_seen_at', '<=', $cutoff)
                    ->orWhereDoesntHave('latestLocation')->orWhereHas('latestLocation', fn ($location) => $location->where('recorded_at', '<=', $cutoff));
            });
        });
    }

    public static function expiredOffer(Builder $query): Builder
    {
        return $query->where('status', 'offered')->whereNull('driver_id')
            ->where('updated_at', '<=', now()->subSeconds(max(1, (int) config('delivery.dispatch.offer_timeout_seconds', 60))))
            ->whereDoesntHave('assignmentAttempts', fn ($attempt) => $attempt->where('status', 'open')->where('expires_at', '>', now()));
    }

    /** Active, recorded physical custody (including merchant-side handover evidence). */
    public static function outstandingCustody(Builder $query): Builder
    {
        return $query->whereNotIn('status', ['returned_to_merchant', 'delivered', 'completed'])
            ->where(fn (Builder $q) => $q->whereIn('status', ['picked_up', 'returning_to_merchant'])
                ->orWhereNotNull('picked_up_at')
                ->orWhereHasMorph('source', [\Modules\Resturants\Models\Order::class, \Modules\Supermarket\Models\SmOrder::class],
                    function (Builder $source, string $type): void {
                        $source->where(fn (Builder $evidence) => $evidence->whereNotNull('picked_up_at')
                            ->when($type === \Modules\Supermarket\Models\SmOrder::class,
                                fn (Builder $store) => $store->orWhereNotNull('store_handover_confirmed_at')));
                    }));
    }

    public static function unsafeCustody(Builder $query): Builder
    {
        // Also flag orphaned custody; activeAssignment() alone excluded missing driver IDs.
        return $query->where(fn (Builder $scope) => $scope->whereIn('status', DeliveryOrder::activeAssignmentStatuses())
            ->orWhere(fn (Builder $custody) => self::outstandingCustody($custody)))
            ->where(function (Builder $q): void {
            $q->whereNull('driver_id')->orWhereDoesntHave('driver')->orWhereHas('driver', fn ($driver) => $driver->where('is_active', false)
                ->orWhereColumn('delivery_drivers.company_id', '!=', 'delivery_orders.company_id')
                ->orWhereDoesntHave('user')->orWhereHas('user', fn ($user) => $user->where('is_active', false))
                ->orWhere(fn ($hold) => $hold->where('is_suspended', true)->where(fn ($reason) => $reason->whereNull('suspension_reason')->orWhere('suspension_reason', '!=', 'financial'))))
                ->orWhereHas('company', fn ($company) => $company->where('is_active', false)
                    ->orWhere(fn ($hold) => $hold->where('is_suspended', true)->where(fn ($reason) => $reason->whereNull('suspension_reason')->orWhere('suspension_reason', '!=', 'financial'))));
        });
    }
}
