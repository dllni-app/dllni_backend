<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\AdminDeliveryAccess;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\DeliveryCompanyFilter;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Modules\Delivery\Services\DeliveryReportService;

final class PlatformDeliveryReports extends Page
{
    public string $companyFilter = '';

    public string $companySearch = '';

    public string $sourceFilter = '';

    public int $periodDays = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'تقارير التوصيل';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.platform-delivery-reports';

    public static function getNavigationGroup(): ?string
    {
        return AdminNavigationGroup::delivery();
    }

    public static function canAccess(): bool
    {
        return AdminDeliveryAccess::allows('platform_delivery_operations.view');
    }

    public function getTitle(): string
    {
        return 'تقارير التوصيل';
    }

    public function periodOptions(): array
    {
        return [
            '7' => __('delivery_company.reports.filters.last_7_days'),
            '30' => __('delivery_company.reports.filters.last_30_days'),
            '90' => __('delivery_company.reports.filters.last_90_days'),
        ];
    }

    public function statusLabel(string $status): string
    {
        return __('delivery_company.orders.enums.status.'.$status);
    }

    public function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);
        $company = DeliveryCompanyFilter::resolve($this->companyFilter);
        abort_unless(in_array($this->sourceFilter, ['', 'restaurant_order', 'supermarket_order'], true), 404);

        return [
            'companyOptions' => DeliveryCompanyFilter::options($this->companySearch, $company),
            'report' => app(DeliveryReportService::class)->platformSummary($company, $this->periodDays, $this->sourceFilter ?: null),
        ];
    }
}
