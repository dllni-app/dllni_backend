<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Pages;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningBookings\Widgets\CleaningBookingStats;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3CashSettlementService;

final class ListCleaningBookings extends ListRecords
{
    protected static string $resource = CleaningBookingResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('cleaning_admin.cleaning_bookings.nav_label');
    }

    public function getSubheading(): ?string
    {
        return __('cleaning_admin.pages.cleaning_bookings.list');
    }

    public function getTabs(): array
    {
        $reporting = app(CleaningOperationsReportingService::class);

        return [
            'all' => Tab::make(__('cleaning_admin.booking_workspace.all')),
            'today' => Tab::make(__('cleaning_admin.booking_workspace.today'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $reporting->scheduledBookingsQuery($query)),
            'understaffed' => Tab::make(__('cleaning_admin.booking_workspace.understaffed'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $reporting->understaffedBookingsQuery($query)),
            'supervisor_review' => Tab::make(__('cleaning_admin.booking_workspace.supervisor_review'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $reporting->supervisorReviewBookingsQuery($query)),
            ...(CleaningV3CashSettlementService::authorized() ? [
                'financial_review' => Tab::make(__('cleaning_admin.booking_workspace.financial_review'))
                    ->modifyQueryUsing(fn (Builder $query): Builder => CleaningV3CashSettlementService::authorized()
                        ? $reporting->financialReviewBookingsQuery($query) : $query->whereRaw('1 = 0')),
            ] : []),
            'attention' => Tab::make(__('cleaning_admin.booking_workspace.attention'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $reporting->needsAttentionQuery(
                    $query,
                    includeFinance: CleaningV3CashSettlementService::authorized(),
                    includeSchedule: \App\Filament\Resources\CleaningScheduleChangeRequests\CleaningScheduleChangeRequestResource::canViewAny(),
                )),
            'completed' => Tab::make(__('cleaning_admin.booking_workspace.completed'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', CleaningBookingStatus::Completed->value)),
            'cancelled' => Tab::make(__('cleaning_admin.booking_workspace.cancelled'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', CleaningBookingStatus::Cancelled->value)),
        ];
    }

    public function getTabsContentComponent(): Component
    {
        return parent::getTabsContentComponent()->extraAttributes(['class' => 'cleaning-booking-task-tabs']);
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CleaningBookingStats::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
