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
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Support\DeliveryWorkEligibility;
use Modules\Delivery\Services\DeliveryCompanyContextService;

final class DeliveryKpiStatsWidget extends StatsOverviewWidget
{
    protected ?string $pollingInterval = '30s';

    protected static bool $isLazy = true;
    protected int|array|null $columns = ['md' => 2, 'xl' => 4];
    protected string $view = 'filament.company.widgets.delivery-overview';
    protected ?DeliveryCompany $resolvedCompany = null;
    protected ?bool $acceptsWork = null;

    private function company(): DeliveryCompany
    {
        abort_unless(self::canView(), 403);
        return $this->resolvedCompany ??= app(DeliveryCompanyContextService::class)->resolveFromUser(auth()->user());
    }

    public function companyAcceptsWork(): bool
    {
        return $this->acceptsWork ??= DeliveryWorkEligibility::mayReceiveWork($this->company());
    }

    public function companyStatusDescription(): ?string
    {
        $company = $this->company();
        if (! $this->companyAcceptsWork() && $company->is_active
            && (! $company->is_suspended || $company->suspension_reason === 'financial')
            && (DeliveryWorkEligibility::financiallyRestricted($company) || $company->platform_dispatch_paused_at !== null)) {
            return __('delivery_company.workspace.recovery_status');
        }
        return null;
    }

    public static function canView(): bool
    {
        return DeliveryOrderResource::canViewAny();
    }

    protected function getStats(): array
    {
        abort_unless(self::canView(), 403);
        $company = $this->company();
        $companyId = $company->id;
        $baseQuery = DeliveryOrder::query()->where('company_id', $companyId);

        $eligible = $this->companyAcceptsWork();
        $availableDrivers = \App\Filament\Company\Support\DriverOperationalStatus::filter(
            DeliveryDriver::query()->where('company_id', $companyId), 'available', $eligible
        )->count();
        $attention = OperationalOrders::query(clone $baseQuery, 'attention')->count();

        return [
            Stat::make(__('delivery_company.orders.stats.active'), OperationalOrders::query(clone $baseQuery, 'active')->count())
                ->icon('heroicon-o-truck')
                ->color('info')
                ->url(DeliveryOrderResource::getUrl('index', ['tab' => 'active'], panel: 'company')),
            Stat::make(__('delivery_company.workspace.attention'), $attention)
                ->icon('heroicon-o-exclamation-triangle')
                ->color($attention > 0 ? 'warning' : 'success')
                ->url(DeliveryOrderResource::getUrl('index', ['tab' => 'attention'], panel: 'company')),
            Stat::make(__('delivery_company.workspace.available_drivers'), $availableDrivers)
                ->icon('heroicon-o-user-group')->color('success')
                ->url(DeliveryDriverResource::canViewAny() ? DeliveryDriverResource::getUrl('index', ['filters' => ['effective_status' => ['value' => 'available']]], panel: 'company') : null),
            Stat::make(
                __('delivery_company.orders.stats.completed_today'),
                OperationalOrders::query(clone $baseQuery, 'completed_today')->count(),
            )
                ->icon('heroicon-o-check-circle')
                ->color('success')->url(DeliveryOrderResource::getUrl('index', ['tab' => 'completed_today'], panel: 'company')),
        ];
    }
}
