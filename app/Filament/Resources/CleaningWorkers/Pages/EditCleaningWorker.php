<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningWorkers\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\Pages\BaseEditWorker;

/** Compatibility entry: one editing implementation for every worker. */
final class EditCleaningWorker extends BaseEditWorker
{
    protected static string $resource = CleaningWorkerResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (\App\Filament\Resources\Workers\WorkerResource::canEdit($this->record)) {
            $this->redirect(\App\Filament\Resources\Workers\WorkerResource::getUrl('edit', ['record' => $this->record]));
        }
    }
}
