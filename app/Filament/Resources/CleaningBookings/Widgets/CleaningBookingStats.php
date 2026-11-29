<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Widgets;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningOperationsReportingService;

final class CleaningBookingStats extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    protected static bool $isLazy = true;

    public static function canView(): bool
    {
        return CleaningBookingResource::canViewAny();
    }

    protected function getStats(): array
    {
        if (! self::canView()) {
            return [];
        }
        $reporting = app(CleaningOperationsReportingService::class);

        return [
            Stat::make(__('cleaning_admin.booking_workspace.today'), $reporting->scheduledBookingsForDay())
                ->description(__('cleaning_admin.booking_workspace.today_description'))
                ->icon('heroicon-o-calendar')->color('primary'),
            Stat::make(__('cleaning_admin.booking_workspace.hold'), $reporting->heldBookingsQuery(CleaningBooking::query())->count())
                ->icon('heroicon-o-clock')
                ->color('warning'),
            Stat::make(__('cleaning_admin.booking.stats.searching'), $this->searchingCount())
                ->icon('heroicon-o-user-group')
                ->color('info'),
            Stat::make(__('cleaning_admin.booking.stats.in_progress'), $this->statusCount(CleaningBookingStatus::InProgress))
                ->icon('heroicon-o-play')
                ->color('success'),
        ];
    }

    private function statusCount(CleaningBookingStatus $status): int
    {
        return CleaningBooking::query()->where('status', $status->value)->count();
    }

    private function searchingCount(): int
    {
        return app(CleaningOperationsReportingService::class)->searchingBookings();
    }
}
