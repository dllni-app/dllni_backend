<?php

declare(strict_types=1);

namespace Modules\Delivery\Support;

use Modules\Delivery\Enums\DeliverySuspensionReason;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryOrder;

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
        return $company !== null && $company->is_active && ! $company->is_suspended && ! self::financiallyRestricted($company);
    }

    /** Call within the assignment or creation transaction; account locks precede company locks. */
    public static function lockCompanyForNewWork(int $companyId): ?DeliveryCompany
    {
        $accounts = DeliveryFinancialAccount::query()->where('owner_type', DeliveryCompany::class)
            ->where('owner_id', $companyId)->orderBy('id')->lockForUpdate()->get();
        $company = DeliveryCompany::query()->lockForUpdate()->find($companyId);
        if (! $company?->is_active || $company->is_suspended || $accounts->contains(fn ($account) =>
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
        return ! self::independentlyRestricted($driver) && (self::financiallyRestricted($driver->company)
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
