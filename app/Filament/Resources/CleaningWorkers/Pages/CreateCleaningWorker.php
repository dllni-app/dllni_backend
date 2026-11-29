<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningWorkers\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\Pages\BaseCreateWorker;

/** Legacy route alias: both entry points use the same worker onboarding flow. */
final class CreateCleaningWorker extends BaseCreateWorker
{
    protected static string $resource = CleaningWorkerResource::class;
}
