<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Pages;

use App\Enums\UserModuleType;
use App\Filament\Resources\CleaningWorkers\Support\AdjustWorkerTrustScoreAction;
use App\Filament\Resources\Workers\Actions\ChangeWorkerAvatarAction;
use App\Filament\Resources\Workers\Pages\Concerns\SyncsWorkerDebtLimit;
use App\Filament\Resources\Workers\Pages\Concerns\SyncsWorkerLinkedUser;
use App\Filament\Resources\Workers\WorkerResource;
use App\Models\WorkerTrustLog;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;
use Modules\Cleaning\Services\CleaningWorkerNotificationService;

abstract class BaseEditWorker extends EditRecord
{
    use SyncsWorkerDebtLimit;
    use SyncsWorkerLinkedUser;

    protected static string $resource = WorkerResource::class;

    private ?int $trustScoreBeforeSave = null;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $this->mutateWorkerDebtLimitFormDataBeforeFill(
            $this->mutateLinkedUserFormDataBeforeFill($data),
        );
    }

    protected function beforeSave(): void
    {
        $user = $this->record->user()->first();
        if ($user !== null && ($user->roles()->exists()
            || ! in_array($user->module_type, [null, UserModuleType::CleaningWorker], true))) {
            throw ValidationException::withMessages([
                'data.user_phone' => __('cleaning_admin.supervisors.account_conflict'),
            ]);
        }

        $this->trustScoreBeforeSave = (int) $this->record->trust_score;
    }

    protected function afterSave(): void
    {
        $this->syncLinkedUserAccount();
        $this->syncWorkerDebtLimitFromForm();
        $this->logManualTrustScoreChange();
    }

    protected function getHeaderActions(): array
    {
        return [
            AdjustWorkerTrustScoreAction::make()
                ->authorize(fn (): bool => static::getResource()::canEdit($this->record)),
            ChangeWorkerAvatarAction::make(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    private function logManualTrustScoreChange(): void
    {
        if ($this->trustScoreBeforeSave === null) {
            return;
        }

        $scoreAfter = (int) $this->record->trust_score;
        if ($scoreAfter === $this->trustScoreBeforeSave) {
            return;
        }

        WorkerTrustLog::query()->create([
            'worker_id' => $this->record->id,
            'cleaning_booking_id' => null,
            'reason' => 'admin_manual_adjustment',
            'score_delta' => $scoreAfter - $this->trustScoreBeforeSave,
            'score_before' => $this->trustScoreBeforeSave,
            'score_after' => $scoreAfter,
        ]);

        app(CleaningWorkerNotificationService::class)->notifyTrustScoreChanged(
            worker: $this->record,
            scoreBefore: $this->trustScoreBeforeSave,
            scoreAfter: $scoreAfter,
        );
    }
}
