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

    public static function unsafeCustody(Builder $query): Builder
    {
        return $query->activeAssignment()->where(function (Builder $q): void {
            $q->whereDoesntHave('driver')->orWhereHas('driver', fn ($driver) => $driver->where('is_active', false)
                ->orWhereDoesntHave('user')->orWhereHas('user', fn ($user) => $user->where('is_active', false))
                ->orWhere(fn ($hold) => $hold->where('is_suspended', true)->where(fn ($reason) => $reason->whereNull('suspension_reason')->orWhere('suspension_reason', '!=', 'financial'))))
                ->orWhereHas('company', fn ($company) => $company->where('is_active', false)
                    ->orWhere(fn ($hold) => $hold->where('is_suspended', true)->where(fn ($reason) => $reason->whereNull('suspension_reason')->orWhere('suspension_reason', '!=', 'financial'))));
        });
    }
}
