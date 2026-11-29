<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Widgets;

use App\Models\Worker;
use App\Filament\Resources\Workers\Support\WorkerDashboardData as Data;
use App\Filament\Resources\Workers\WorkerResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class WorkerStats extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    protected static bool $isLazy = true;

    protected function getStats(): array
    {
        $base = WorkerResource::getEloquentQuery()->withoutEagerLoads();
        return [
            Stat::make(__('cleaning_admin.workers.stats.total'), (clone $base)->count())
                ->icon('heroicon-o-user-group')
                ->color('primary'),
            Stat::make(__('cleaning_admin.workers.stats.active'), Data::accountQuery(clone $base, 'active')->count())
                ->icon('heroicon-o-check-circle')
                ->color('success'),
            Stat::make(__('cleaning_admin.workers.stats.suspended'), Data::accountQuery(clone $base, 'suspended')->count())
                ->icon('heroicon-o-no-symbol')
                ->color('danger'),
            Stat::make(__('cleaning_admin.worker_workspace.account.inactive'), Data::accountQuery(clone $base, 'inactive')->count())
                ->icon('heroicon-o-user-minus')
                ->color('gray'),
        ];
    }
}
