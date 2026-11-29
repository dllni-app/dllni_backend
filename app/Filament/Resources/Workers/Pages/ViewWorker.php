<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Pages;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningWorkers\Support\AdjustWorkerTrustScoreAction;
use App\Filament\Resources\SystemUsers\Support\ResetAccountPasswordAction;
use App\Filament\Resources\Workers\Support\WorkerSuspensionActions;
use App\Filament\Resources\Workers\WorkerResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Url;

final class ViewWorker extends ViewRecord
{
    #[Url(as: 'section')]
    public string $workerSection = 'profile';

    public string $ratingDirection = 'customer_to_worker';

    public function selectRatingDirection(string $direction): void
    {
        abort_unless(in_array($direction, ['customer_to_worker', 'worker_to_customer'], true), 422);
        $this->ratingDirection = $direction;
    }

    protected static string $resource = WorkerResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->validateWorkerSection();
    }

    public function updatedWorkerSection(): void
    {
        $this->validateWorkerSection();
    }

    protected function getHeaderActions(): array
    {
        return [
            AdjustWorkerTrustScoreAction::make()
                ->authorize(fn (): bool => self::getResource()::canEdit($this->record)),
            ...WorkerSuspensionActions::make(),
            ResetAccountPasswordAction::make(),
            EditAction::make(),
        ];
    }

    private function validateWorkerSection(): void
    {
        if (! in_array($this->workerSection, ['profile', 'history', 'reviews', 'finance'], true)
            || ($this->workerSection === 'history' && ! CleaningBookingResource::canViewAny())) {
            $this->workerSection = 'profile';
        }
    }
}
