<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningWorkers\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\CleaningWorkers\Support\AdjustWorkerTrustScoreAction;
use App\Filament\Resources\CleaningWorkers\Widgets\CleaningWorkerPenaltyStats;
use App\Filament\Resources\SystemUsers\Support\ResetAccountPasswordAction;
use App\Filament\Resources\Workers\Support\WorkerSuspensionActions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

final class ViewCleaningWorker extends ViewRecord
{
    protected static string $resource = CleaningWorkerResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (\App\Filament\Resources\Workers\WorkerResource::canView($this->record)) {
            $this->redirect(\App\Filament\Resources\Workers\WorkerResource::getUrl('view', ['record' => $this->record]));
        }
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CleaningWorkerPenaltyStats::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            AdjustWorkerTrustScoreAction::make()->authorize(fn (): bool => self::getResource()::canEdit($this->record)),
            ...WorkerSuspensionActions::make(),
            ResetAccountPasswordAction::make(),
            EditAction::make(),
        ];
    }
}
