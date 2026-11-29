<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningV3VisitDispatches\Pages;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningV3VisitDispatches\CleaningV3VisitDispatchResource;
use Filament\Resources\Pages\ListRecords;

final class ListCleaningV3VisitDispatches extends ListRecords
{
    protected static string $resource = CleaningV3VisitDispatchResource::class;

    public function mount(): void
    {
        parent::mount();
        abort_unless(CleaningV3VisitDispatchResource::canViewAny(), 403);
        if (CleaningBookingResource::canViewAny()) {
            $this->redirect(CleaningBookingResource::getUrl('index', ['tab' => 'understaffed']));
        }
    }

    public function getSubheading(): ?string
    {
        return __('cleaning_admin.dispatch.description');
    }
}
