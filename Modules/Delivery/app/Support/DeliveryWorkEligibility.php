<?php

declare(strict_types=1);

namespace Modules\Delivery\Support;

use Modules\Delivery\Enums\DeliverySuspensionReason;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryOrder;
use Illuminate\Database\Eloquent\Builder;

final class DeliveryWorkEligibility
{
    public static function financiallyRestricted(DeliveryCompany $company): bool
    {
        return ($company->is_suspended && $company->suspension_reason === DeliverySuspensionReason::Financial->value)
            || DeliveryFinancialAccount::query()->where('owner_type', DeliveryCompany::class)->where('owner_id', $company->id)
                ->where(fn ($q) => $q->where(fn ($s) => $s->where('is_suspended', true)->where('suspension_reason', 'financial'))
                    ->orWhere(fn ($limit) => $limit->where('financial_limit', '>', 0)->whereColumn('current_balance', '>=', 'financial_limit')))->exists();
    }

    public static function mayReceiveWork(?DeliveryCompany $company): bool
    {
        return $company !== null && $company->is_active && ! $company->is_suspended && $company->platform_dispatch_paused_at === null && ! self::financiallyRestricted($company);
    }

    /** Effective availability across authorized platform scope, with the same financial predicates. */
    public static function availableAcrossCompanies(Builder $query): Builder
    {
        return self::driverStatusQuery($query, 'available', null);
    }

    public static function companyAcceptsWorkQuery(Builder $company): Builder
    {
        return $company->where('is_active', true)
            ->where('is_suspended', false)
            ->whereNull('platform_dispatch_paused_at')
            ->whereDoesntHave('financialAccounts', fn (Builder $account) => $account->where(fn (Builder $account) => $account
                ->where(fn (Builder $hold) => $hold->where('is_suspended', true)->where('suspension_reason', 'financial'))
                ->orWhere(fn (Builder $limit) => $limit->where('financial_limit', '>', 0)->whereColumn('current_balance', '>=', 'financial_limit'))));
    }

    /** Read-side operational buckets; caller must scope the driver query. */
    public static function driverStatusQuery(Builder $query, string $state, ?bool $companyAcceptsWork): Builder
    {
        if (! in_array($state, ['available', 'busy', 'offline', 'restricted', 'inactive'], true)) {
            return $query;
        }
        if ($state === 'inactive') {
            return $query->where(fn (Builder $q) => $q->where('is_active', false)
                ->orWhereDoesntHave('user', fn (Builder $user) => $user->where('is_active', true)));
        }
        $query->where('is_active', true)->whereHas('user', fn (Builder $user) => $user->where('is_active', true));
        if ($state === 'restricted') {
            if ($companyAcceptsWork === null) {
                return $query->where(fn (Builder $q) => $q->where('is_suspended', true)
                    ->orWhereDoesntHave('company', fn (Builder $company) => self::companyAcceptsWorkQuery($company)));
            }

            return $companyAcceptsWork ? $query->where('is_suspended', true) : $query;
        }
        if ($companyAcceptsWork === false) {
            return $query->whereRaw('1 = 0');
        }
        if ($companyAcceptsWork === null) {
            $query->whereHas('company', fn (Builder $company) => self::companyAcceptsWorkQuery($company));
        }
        $query->where('is_suspended', false);
        if ($state === 'busy') {
            return $query->whereHas('orders', fn (Builder $orders) => $orders->activeAssignment());
        }
        $query->whereDoesntHave('orders', fn (Builder $orders) => $orders->activeAssignment());
        return $state === 'available' ? $query->where('availability_status', 'available')
            : $query->where(fn (Builder $q) => $q->whereNull('availability_status')->orWhere('availability_status', '!=', 'available'));
    }

    /** Call within the assignment or creation transaction; account locks precede company locks. */
    public static function lockCompanyForNewWork(int $companyId): ?DeliveryCompany
    {
        $accounts = DeliveryFinancialAccount::query()->where('owner_type', DeliveryCompany::class)
            ->where('owner_id', $companyId)->orderBy('id')->lockForUpdate()->get();
        $company = DeliveryCompany::query()->lockForUpdate()->find($companyId);
        if (! $company?->is_active || $company->is_suspended || $company->platform_dispatch_paused_at !== null || $accounts->contains(fn ($account) =>
            ($account->is_suspended && $account->suspension_reason === 'financial')
            || ((float) $account->financial_limit > 0 && (float) $account->current_balance >= (float) $account->financial_limit))) {
            return null;
        }
        return $company;
    }

    public static function independentlyRestricted(DeliveryDriver $driver): bool
    {
        $company = $driver->company;
        return ! $driver->is_active || ! $driver->user?->is_active || ! $company?->is_active
            || ($company->is_suspended && $company->suspension_reason !== 'financial')
            || ($driver->is_suspended && $driver->suspension_reason !== 'financial');
    }

    public static function completionOnly(DeliveryDriver $driver): bool
    {
        return ! self::independentlyRestricted($driver) && (self::financiallyRestricted($driver->company) || $driver->company->platform_dispatch_paused_at !== null
            || ($driver->is_suspended && $driver->suspension_reason === 'financial'))
            && $driver->orders()->where('company_id', $driver->company_id)->activeAssignment()->exists();
    }

    public static function mayAuthenticate(DeliveryDriver $driver): bool
    {
        return ! self::independentlyRestricted($driver)
            && ((! $driver->is_suspended && self::mayReceiveWork($driver->company)) || self::completionOnly($driver));
    }

    public static function mayOperate(DeliveryDriver $driver, DeliveryOrder $order): bool
    {
        return ! self::independentlyRestricted($driver)
            && ((! $driver->is_suspended && self::mayReceiveWork($driver->company)) || self::completionOnly($driver))
            && DriverOrderAccess::isAssigned($driver, $order)
            && in_array($order->status, DeliveryOrder::activeAssignmentStatuses(), true);
    }
}
