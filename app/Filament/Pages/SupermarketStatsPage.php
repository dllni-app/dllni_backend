<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Concerns\ResolvesSupermarketNavigationGroup;
use App\Filament\Resources\SmStores\SmStoreResource;
use App\Filament\Support\AdminUiFormatter;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Modules\Supermarket\Enums\SmOrderStatus;

final class SupermarketStatsPage extends Page
{
    use AuthorizesPlatformAdminResource;
    use ResolvesSupermarketNavigationGroup;

    public string $search = '';

    public string $dateRange = '30';

    public int $reportPage = 1;

    public string $groupBy = 'store';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = null;

    protected static ?int $navigationSort = 14;

    protected string $view = 'filament.supermarket-admin.pages.supermarket-stats';

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::supermarkets();
    }

    public static function canAccess(): bool
    {
        return self::dashboardAllowed('supermarket_orders.view');
    }

    public static function getNavigationLabel(): string
    {
        return __('supermarket_admin.stats.nav_title');
    }

    public static function getNavigationTooltip(): ?string
    {
        return __('supermarket_admin.stats.description');
    }

    public function getTitle(): string|Htmlable
    {
        return __('supermarket_admin.stats.title');
    }

    public function updatedSearch(): void
    {
        $this->reportPage = 1;
    }

    public function updatedDateRange(): void
    {
        $this->reportPage = 1;
    }

    public function updatedGroupBy(): void
    {
        $this->reportPage = 1;
    }

    public function getViewData(): array
    {
        $search = mb_trim($this->search);
        $days = max(7, min(366, (int) $this->dateRange));
        $from = now()->subDays($days - 1)->startOfDay();
        $to = now();

        $base = DB::table('sm_orders')
            ->join('sm_stores', 'sm_stores.id', '=', 'sm_orders.store_id')
            ->whereBetween('sm_orders.created_at', [$from, $to])
            ->where('sm_orders.status', SmOrderStatus::Completed->value)
            ->when($search !== '', fn ($query) => $query->where('sm_stores.name', 'like', '%'.$search.'%'));

        $totals = (clone $base)->selectRaw(
            'COUNT(*) as orders_count, COALESCE(SUM(sm_orders.total_amount), 0) as order_value, COUNT(DISTINCT sm_orders.store_id) as stores_count'
        )->first();

        $totalOrders = (int) $totals->orders_count;
        $totalRevenue = (float) $totals->order_value;
        $averageOrderValue = $totalOrders > 0 ? $totalRevenue / $totalOrders : 0.0;

        $byDay = $this->groupBy === 'day';
        $query = (clone $base)
            ->selectRaw('sm_orders.store_id, sm_stores.name as store_name')
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(sm_orders.total_amount), 0) as orders_revenue')
            ->groupBy('sm_orders.store_id', 'sm_stores.name');
        if ($byDay) {
            $query->selectRaw('DATE(sm_orders.created_at) as date')
                ->groupBy(DB::raw('DATE(sm_orders.created_at)'))->orderByDesc('date');
        }
        $query->orderBy('store_name')->orderBy('sm_orders.store_id');

        $dailyStats = $query->paginate(25, ['*'], 'supermarketStatsPage', max(1, $this->reportPage));
        if ($dailyStats->currentPage() > $dailyStats->lastPage()) {
            $dailyStats = $query->paginate(25, ['*'], 'supermarketStatsPage', $dailyStats->lastPage());
        }

        return [
            'dailyStats' => $dailyStats,
            'byDay' => $byDay,
            'canViewStores' => SmStoreResource::canViewAny(),
            'summary' => [
                'totalOrders' => $totalOrders,
                'totalRevenue' => round($totalRevenue, 2),
                'averageOrderValue' => round($averageOrderValue, 2),
                'trackedStores' => (int) $totals->stores_count,
                'totalRevenueFormatted' => AdminUiFormatter::formatCurrency(round($totalRevenue, 2)),
                'averageOrderValueFormatted' => AdminUiFormatter::formatCurrency(round($averageOrderValue, 2)),
            ],
            'filterOptions' => [
                'range' => [
                    '7' => __('supermarket_admin.filters.last_7_days'),
                    '30' => __('supermarket_admin.filters.last_30_days'),
                    '90' => __('supermarket_admin.filters.last_90_days'),
                ],
            ],
        ];
    }
}
