<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemAlerts\Pages;

use App\Filament\Pages\CleaningWorkersLiveMap;
use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningBookings\Widgets\CleaningBookingTrackingWidget;
use App\Models\Worker;
use Filament\Actions\Action;
use Modules\Cleaning\Models\CleaningBooking;
use App\Filament\Support\SystemAlertActions;
use Filament\Resources\Pages\ViewRecord;

final class ViewSystemAlert extends ViewRecord
{
    protected static string $resource = SystemAlertResource::class;

    protected function getFooterWidgets(): array
    {
        $booking = $this->record->booking;

        return $booking instanceof CleaningBooking && CleaningBookingResource::canView($booking)
            ? [CleaningBookingTrackingWidget::make(['record' => $booking])]
            : [];
    }

    protected function getHeaderActions(): array
    {
        $actions = SystemAlertActions::make();

        if ($this->record->booking instanceof Worker && CleaningWorkersLiveMap::canAccess()) {
            array_unshift(
                $actions,
                Action::make('openLiveMap')
                    ->label('عرض على خريطة الرصد')
                    ->icon('heroicon-o-map-pin')
                    ->color('primary')
                    ->url(CleaningWorkersLiveMap::getUrl(['worker' => $this->record->booking->id])),
            );
        }

        return $actions;
    }
}
