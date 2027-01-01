<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningFinancialPenalties\Pages;

use App\Filament\Resources\CleaningFinancialPenalties\CleaningFinancialPenaltyResource;
use App\Filament\Resources\CleaningFinancialPenalties\Widgets\CleaningWorkersBulkFinance;
use Filament\Resources\Pages\ListRecords;

final class ListCleaningFinancialPenalties extends ListRecords
{
    protected static string $resource = CleaningFinancialPenaltyResource::class;

    protected function getHeaderWidgets(): array
    {
        return [CleaningWorkersBulkFinance::class];
    }
}
