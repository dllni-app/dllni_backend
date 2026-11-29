<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningWorkers\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\CleaningWorkers\Widgets\CleaningWorkerFinancialStats;
use App\Filament\Resources\Workers\WorkerResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListCleaningWorkers extends ListRecords
{
    protected static string $resource = CleaningWorkerResource::class;

    public function mount(): void
    {
        parent::mount();
        abort_unless(CleaningWorkerResource::canViewAny(), 403);
        if (WorkerResource::canViewAny()) {
            $this->redirect(WorkerResource::getUrl('index'));
        }
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CleaningWorkerFinancialStats::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
