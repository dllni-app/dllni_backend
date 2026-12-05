<?php

declare(strict_types=1);

namespace App\Filament\Company\Widgets;

use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Support\OperationalOrders;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryCompanyContextService;

final class DeliveryKpiStatsWidget extends StatsOverviewWidget
{
    protected ?string $pollingInterval = '30s';

    protected static bool $isLazy = true;

    public static function canView(): bool
    {
        return DeliveryOrderResource::canViewAny();
    }

    protected function getStats(): array
    {
        abort_unless(self::canView(), 403);
        $company = app(DeliveryCompanyContextService::class)->resolveFromUser(auth()->user());
        $companyId = $company->id;
        $baseQuery = DeliveryOrder::query()->where('company_id', $companyId);

        $eligible = \Modules\Delivery\Support\DeliveryWorkEligibility::mayReceiveWork($company);
        $availableDrivers = $eligible ? DeliveryDriver::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where('is_suspended', false)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->where('availability_status', 'available')
            ->whereDoesntHave('orders', fn ($query) => $query->activeAssignment())
            ->count() : 0;
        $attention = OperationalOrders::query(clone $baseQuery, 'attention')->count();

        return [
            Stat::make(__('delivery_company.workspace.company_status'), __('delivery_company.workspace.'.($eligible ? 'company_operational' : 'company_restricted')))
                ->description(! $eligible && \Modules\Delivery\Support\DeliveryWorkEligibility::financiallyRestricted($company) ? __('delivery_company.workspace.recovery_status') : __('delivery_company.workspace.last_update').': '.now()->format('H:i:s'))
                ->color($eligible ? 'success' : 'danger'),
            Stat::make(__('delivery_company.orders.stats.active'), OperationalOrders::query(clone $baseQuery, 'active')->count())
                ->icon('heroicon-o-truck')
                ->color('info')
                ->url(DeliveryOrderResource::getUrl('index', ['activeTab' => 'active'], panel: 'company')),
            Stat::make(__('delivery_company.workspace.attention'), $attention)
                ->icon('heroicon-o-exclamation-triangle')
                ->color($attention > 0 ? 'warning' : 'success')
                ->url(DeliveryOrderResource::getUrl('index', ['activeTab' => 'attention'], panel: 'company')),
            Stat::make(__('delivery_company.workspace.available_drivers'), $availableDrivers)
                ->icon('heroicon-o-user-group')->color('success'),
            Stat::make(
                __('delivery_company.orders.stats.completed_today'),
                OperationalOrders::query(clone $baseQuery, 'completed_today')->count(),
            )
                ->icon('heroicon-o-check-circle')
                ->color('success')->url(DeliveryOrderResource::getUrl('index', ['activeTab' => 'completed_today'], panel: 'company')),
        ];
    }
}
