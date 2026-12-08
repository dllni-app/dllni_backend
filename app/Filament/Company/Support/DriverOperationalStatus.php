<?php

declare(strict_types=1);

namespace App\Filament\Company\Support;

use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Support\DeliveryWorkEligibility;

/** Read-only company-panel projection, not a new driver lifecycle. */
final class DriverOperationalStatus
{
    public static function options(): array
    {
        return collect(['available', 'busy', 'offline', 'restricted', 'inactive'])
            ->mapWithKeys(fn (string $state) => [$state => self::label($state)])->all();
    }

    public static function label(string $state): string
    {
        return in_array($state, ['restricted', 'inactive'], true)
            ? __('delivery_company.workspace.'.$state)
            : __('delivery_company.drivers.enums.availability.'.$state);
    }

    public static function color(string $state): string
    {
        return match ($state) {
            'available' => 'success', 'busy' => 'info', 'restricted' => 'warning',
            default => 'gray',
        };
    }

    public static function filter(Builder $query, string $state, bool $companyAcceptsWork): Builder
    {
        return DeliveryWorkEligibility::driverStatusQuery($query, $state, $companyAcceptsWork);
    }

    public static function project(Builder $query, DeliveryCompany $company): Builder
    {
        $acceptsWork = DeliveryWorkEligibility::mayReceiveWork($company);
        $financialOnly = ! $acceptsWork && $company->is_active
            && (! $company->is_suspended || $company->suspension_reason === 'financial')
            && (DeliveryWorkEligibility::financiallyRestricted($company) || $company->platform_dispatch_paused_at !== null);
        if ($query->getQuery()->columns === null) {
            $query->select('delivery_drivers.*');
        }
        return $query
            ->selectRaw('? as company_accepts_work, ? as company_financial_only', [(int) $acceptsWork, (int) $financialOnly])
            ->withExists(['orders as has_active_assignment' => fn (Builder $orders) => $orders->activeAssignment()])
            ->with(['user', 'latestLocation', 'orders' => fn ($orders) => $orders
                ->select(['id', 'company_id', 'driver_id', 'order_number', 'status', 'updated_at'])
                ->where('company_id', $company->id)->activeAssignment()->latest('updated_at')->latest('id')]);
    }

    public static function state(DeliveryDriver $driver): string
    {
        if (! $driver->is_active || ! $driver->user?->is_active) {
            return 'inactive';
        }
        $acceptsWork = $driver->getAttributes()['company_accepts_work'] ?? null;
        if ($driver->is_suspended || ! ($acceptsWork ?? DeliveryWorkEligibility::mayReceiveWork($driver->company))) {
            return 'restricted';
        }
        if (self::hasActiveAssignment($driver)) {
            return 'busy';
        }
        return $driver->availability_status === 'available' ? 'available' : 'offline';
    }

    public static function hasActiveAssignment(DeliveryDriver $driver): bool
    {
        return (bool) ($driver->getAttributes()['has_active_assignment'] ?? $driver->orders()->activeAssignment()->exists());
    }

    public static function activeOrder(DeliveryDriver $driver): ?DeliveryOrder
    {
        if (! $driver->relationLoaded('orders')) {
            return $driver->orders()->where('company_id', $driver->company_id)->activeAssignment()->latest('updated_at')->latest('id')->first();
        }
        return $driver->orders->first(fn (DeliveryOrder $order): bool => (int) $order->company_id === (int) $driver->company_id
            && in_array($order->status, DeliveryOrder::activeAssignmentStatuses(), true));
    }

    public static function orderUrl(DeliveryDriver $driver): ?string
    {
        $order = self::activeOrder($driver);
        return $order && DeliveryOrderResource::canView($order)
            ? DeliveryOrderResource::getUrl('view', ['record' => $order], panel: 'company') : null;
    }

    public static function completionDescription(DeliveryDriver $driver): ?string
    {
        if (self::state($driver) !== 'restricted' || self::activeOrder($driver) === null) {
            return null;
        }
        if (! array_key_exists('company_financial_only', $driver->getAttributes())) {
            return DeliveryWorkEligibility::completionOnly($driver) ? __('delivery_company.workspace.completion_only') : null;
        }
        if ($driver->is_suspended && $driver->suspension_reason !== 'financial') {
            return null;
        }
        $financial = $driver->getAttribute('company_financial_only')
            || ($driver->getAttribute('company_accepts_work') && $driver->is_suspended && $driver->suspension_reason === 'financial');
        return $financial ? __('delivery_company.workspace.completion_only') : null;
    }
}
