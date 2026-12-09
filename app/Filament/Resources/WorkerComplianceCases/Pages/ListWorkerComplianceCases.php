<?php

declare(strict_types=1);

namespace App\Filament\Resources\WorkerComplianceCases\Pages;

use App\Filament\Resources\WorkerComplianceCases\WorkerComplianceCaseResource;
use Filament\Resources\Pages\ListRecords;

final class ListWorkerComplianceCases extends ListRecords
{
    protected static string $resource = WorkerComplianceCaseResource::class;

}
