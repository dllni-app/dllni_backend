<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\Restaurants\RestaurantResource;
use App\Filament\Support\AdminUiFormatter;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

final class RestaurantStatsPage extends Page
{
    use AuthorizesPlatformAdminResource;

    public string $search = '';

    public string $dateRange = '30';

    public string $groupBy = 'restaurant';

    public int $reportPage = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = null;

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.cleaning-admin.pages.restaurant-stats';

    public static function canAccess(): bool
    {
        return self::dashboardAllowed('restaurant_orders.view');
    }

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::restaurants();
    }

    public static function getNavigationLabel(): string
    {
        return __('restaurant_admin.stats.nav_title');
    }

    public static function getNavigationTooltip(): ?string
    {
        return __('restaurant_admin.stats.description');
    }

    public function getTitle(): string|Htmlable
    {
        return __('restaurant_admin.stats.title');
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
        $base = DB::table('orders')
            ->join('restaurants', 'restaurants.id', '=', 'orders.restaurant_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->where('orders.status', 'completed')
            ->when($search !== '', fn ($query) => $query->where('restaurants.name', 'like', '%'.$search.'%'));

        $totals = (clone $base)->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(orders.total_amount), 0) as order_value, COUNT(DISTINCT orders.restaurant_id) as restaurants_count')->first();
        $totalOrders = (int) $totals->orders_count;
        $totalRevenue = (float) $totals->order_value;
        $averageOrderValue = $totalOrders > 0 ? $totalRevenue / $totalOrders : 0.0;

        $query = (clone $base)->selectRaw('orders.restaurant_id, restaurants.name as restaurant_name, COUNT(*) as orders_count, COALESCE(SUM(orders.total_amount), 0) as order_value, COALESCE(AVG(orders.total_amount), 0) as average_order_value')
            ->groupBy('orders.restaurant_id', 'restaurants.name');
        $period = match ($this->groupBy) {
            'day' => 'DATE(orders.created_at)',
            'month' => 'SUBSTR(orders.created_at, 1, 7)',
            default => null,
        };
        if ($period !== null) {
            $query->selectRaw($period.' as period')->groupByRaw($period)->orderByDesc('period');
        }
        $query->orderByDesc('order_value')->orderBy('orders.restaurant_id');
        $rows = $query->paginate(25, ['*'], 'restaurantStatsPage', max(1, $this->reportPage));
        if ($rows->currentPage() > $rows->lastPage()) {
            $rows = $query->paginate(25, ['*'], 'restaurantStatsPage', $rows->lastPage());
        }

        return [
            'rows' => $rows,
            'showPeriod' => $period !== null,
            'canViewRestaurants' => RestaurantResource::canViewAny(),
            'summary' => [
                'totalOrders' => $totalOrders,
                'totalRevenue' => round($totalRevenue, 2),
                'averageOrderValue' => round($averageOrderValue, 2),
                'trackedRestaurants' => (int) $totals->restaurants_count,
                'totalRevenueFormatted' => AdminUiFormatter::formatCurrency(round($totalRevenue, 2)),
                'averageOrderValueFormatted' => AdminUiFormatter::formatCurrency(round($averageOrderValue, 2)),
            ],
            'filterOptions' => [
                'range' => [
                    '7' => __('restaurant_admin.filters.last_7_days'),
                    '30' => __('restaurant_admin.filters.last_30_days'),
                    '90' => __('restaurant_admin.filters.last_90_days'),
                ],
            ],
        ];
    }
}
