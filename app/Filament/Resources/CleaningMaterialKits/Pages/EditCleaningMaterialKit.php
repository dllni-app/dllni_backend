<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterialKits\Pages;

use App\Filament\Resources\CleaningMaterialKits\CleaningMaterialKitResource;
use App\Filament\Resources\CleaningMaterials\CleaningMaterialResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;
use Modules\Cleaning\Services\CleaningV3MaterialPreparation;

final class EditCleaningMaterialKit extends EditRecord
{
    protected static string $resource = CleaningMaterialKitResource::class;

    protected function getFormActions(): array
    {
        if ($this->getRecord()->booking?->contract_version !== 'v3') {
            return parent::getFormActions();
        }

        return [$this->getCancelFormAction()];
    }

    protected function getHeaderActions(): array
    {
        if ($this->getRecord()->booking?->contract_version !== 'v3') {
            return parent::getHeaderActions();
        }

        return [
            Action::make('prepare_materials')->label('تأكيد تجهيز المواد')
                ->visible(fn (): bool => $this->getRecord()->status === CleaningBookingMaterialKit::PREPARING
                    && ! in_array($this->getRecord()->booking->status->value, ['cancelled', 'completed', 'partially_completed'], true))
                ->disabled(function (): bool {
                    try {
                        $projection = app(CleaningV3MaterialPreparation::class)->projection($this->getRecord()->booking);
                        return $projection['lines'] === [] || collect($projection['lines'])->contains(fn (array $line): bool => $line['missing'] > 0);
                    } catch (\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                        return true;
                    }
                })
                ->authorize(fn (): bool => CleaningMaterialKitResource::canEdit($this->getRecord()))
                ->action(function (): void {
                    abort_unless(CleaningMaterialKitResource::canEdit($this->getRecord()), 403);
                    try {
                        app(CleaningV3MaterialPreparation::class)->prepare($this->getRecord()->booking, auth()->id());
                    } catch (\DomainException|\InvalidArgumentException $exception) {
                        Notification::make()->title(__('cleaning_catalog.materials.fields.preparation_unavailable'))->danger()->send();
                        $this->getRecord()->refresh();
                        return;
                    }
                    $this->getRecord()->refresh();
                    $this->refreshFormData(['status', 'prepared_at']);
                    Notification::make()->title('تم تجهيز مواد التنظيف')->success()->send();
                }),
            Action::make('open_stock')->label('فتح المخزون')->color('gray')
                ->visible(fn (): bool => CleaningMaterialResource::canViewAny())
                ->url(fn (): string => CleaningMaterialResource::getUrl('index')),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $booking = CleaningBooking::query()->whereKey($record->cleaning_booking_id)->lockForUpdate()->firstOrFail();
            $record = CleaningBookingMaterialKit::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($booking->contract_version === 'v3') {
                // The explicit preparation action is the only V3 status writer.
                throw ValidationException::withMessages(['data.status' => __('cleaning_catalog.materials.fields.preparation_unavailable')]);
            }
            if (($data['status'] ?? null) === CleaningBookingMaterialKit::RECEIVED && $record->status !== CleaningBookingMaterialKit::RECEIVED) {
                throw ValidationException::withMessages(['data.status' => __('cleaning_catalog.materials.fields.preparation_unavailable')]);
            }
            if (in_array($record->status, [CleaningBookingMaterialKit::READY, CleaningBookingMaterialKit::RECEIVED], true)
                && isset($data['status']) && $data['status'] !== $record->status) {
                throw ValidationException::withMessages(['data.status' => __('cleaning_catalog.materials.statuses.received')]);
            }
            unset($data['prepared_at'], $data['prepared_by_id']);
            if (($data['status'] ?? null) === CleaningBookingMaterialKit::READY && $record->status === CleaningBookingMaterialKit::PREPARING) {
                if (in_array($booking->status->value, ['cancelled', 'completed', 'partially_completed'], true)) {
                    throw ValidationException::withMessages(['data.status' => __('cleaning_catalog.materials.fields.preparation_unavailable')]);
                }
                $data['prepared_at'] ??= now();
                $data['prepared_by_id'] = auth()->id();
            }
            return parent::handleRecordUpdate($record, $data);
        }, 3);
    }
}
