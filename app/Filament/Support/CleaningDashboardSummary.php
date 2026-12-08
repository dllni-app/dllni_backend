<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningScheduleChangeRequests\CleaningScheduleChangeRequestResource;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3CashSettlementService;

final class CleaningDashboardSummary
{
    public static function bookings(int $previewLimit = 3): ?array
    {
        if (! CleaningBookingResource::canViewAny()) {
            return null;
        }

        $reporting = app(CleaningOperationsReportingService::class);
        $attention = $reporting->needsAttentionQuery(
            CleaningBooking::query(),
            includeFinance: CleaningV3CashSettlementService::authorized(),
            includeSchedule: CleaningScheduleChangeRequestResource::canViewAny(),
        );
        $count = (clone $attention)->count();
        $url = CleaningBookingResource::getUrl('index', ['tab' => 'attention']);

        return [
            'metrics' => [
                ['label' => __('cleaning_admin.booking_workspace.today'), 'value' => $reporting->scheduledBookingsForDay(), 'url' => CleaningBookingResource::getUrl('index', ['tab' => 'today'])],
                ['label' => __('cleaning_admin.booking_workspace.attention'), 'value' => $count, 'url' => $url, 'tone' => $count > 0 ? 'warning' : 'neutral'],
                ['label' => __('cleaning_admin.booking.stats.in_progress'), 'value' => CleaningBooking::query()->where('status', CleaningBookingStatus::InProgress->value)->count()],
            ],
            'attentionCount' => $count,
            'attentionUrl' => $url,
            'items' => $attention->oldest('scheduled_date')->orderBy('id')->limit($previewLimit)->get()
                ->map(fn (CleaningBooking $booking): array => [
                    'label' => $booking->booking_number,
                    'meta' => __('cleaning_admin.booking_workspace.attention'),
                    'url' => CleaningBookingResource::getUrl('view', ['record' => $booking]),
                    'tone' => 'warning',
                ])->all(),
        ];
    }
}
