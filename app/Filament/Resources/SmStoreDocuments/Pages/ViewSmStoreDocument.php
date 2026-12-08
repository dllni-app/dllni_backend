<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmStoreDocuments\Pages;

use App\Filament\Resources\SmStoreDocuments\SmStoreDocumentResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Supermarket\Enums\SmDocumentType;
use Modules\Supermarket\Models\SmStoreDocument;

final class ViewSmStoreDocument extends ViewRecord
{
    protected static string $resource = SmStoreDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('attachment')
                ->label('فتح الوثيقة المرفقة')
                ->icon('heroicon-o-document-arrow-down')
                ->authorize(fn (): bool => SmStoreDocumentResource::canView($this->record))
                ->disabled(fn (): bool => $this->attachmentPath() === null)
                ->action(function () {
                    abort_unless(SmStoreDocumentResource::canView($this->record), 403);
                    $path = $this->attachmentPath();
                    abort_if($path === null, 404);

                    return Storage::disk('local')->download($path);
                }),
            $this->reviewAction('approve', 'approved', __('supermarket_admin.form.approve'), 'success'),
            $this->reviewAction('reject', 'rejected', __('supermarket_admin.form.reject'), 'danger'),
            $this->reviewAction('reset_review', 'pending', 'إعادة للمراجعة', 'gray'),
            Action::make('document_details')
                ->label('تصحيح بيانات الوثيقة')
                ->authorize(fn (): bool => SmStoreDocumentResource::canEdit($this->record))
                ->form([
                    Select::make('document_type')->label(__('supermarket_admin.form.document_type'))
                        ->options(collect(SmDocumentType::cases())->mapWithKeys(fn ($type) => [$type->value => __('supermarket_admin.enums.document_type.'.$type->value)])->all())
                        ->required()->default(fn () => $this->record->document_type?->value),
                    DateTimePicker::make('expires_at')->label('تاريخ الانتهاء')->default(fn () => $this->record->expires_at),
                ])
                ->action(function (array $data): void {
                    abort_unless(SmStoreDocumentResource::canEdit($this->record), 403);
                    DB::transaction(function () use ($data): void {
                        $record = SmStoreDocument::query()->lockForUpdate()->findOrFail($this->record->getKey());
                        $record->update($data);
                        activity('supermarket_documents')->performedOn($record)->causedBy(auth()->user())
                            ->withProperties(['document_type' => $record->document_type->value, 'expires_at' => $record->expires_at])
                            ->log('supermarket_document_metadata_changed');
                    });
                    $this->redirect(SmStoreDocumentResource::getUrl('view', ['record' => $this->record]));
                }),
        ];
    }

    private function attachmentPath(): ?string
    {
        $path = (string) $this->record->file_path;
        // Only relative paths in the existing private document namespace, never URLs or arbitrary files.
        if (! preg_match('~\Adocuments/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:pdf|png|jpe?g|webp)\z~i', $path)) {
            return null;
        }

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    private function reviewAction(string $name, string $target, string $label, string $color): Action
    {
        $action = Action::make($name)->label($label)->color($color)
            ->authorize(fn (): bool => SmStoreDocumentResource::canEdit($this->record))
            ->visible(fn (): bool => $this->record->verification_status !== $target)
            ->requiresConfirmation()
            ->action(function (array $data) use ($target): void {
                abort_unless(SmStoreDocumentResource::canEdit($this->record), 403);
                DB::transaction(function () use ($data, $target): void {
                    $record = SmStoreDocument::query()->lockForUpdate()->findOrFail($this->record->getKey());
                    abort_unless($record->verification_status === $this->record->verification_status, 409);
                    $record->update([
                        'verification_status' => $target,
                        'verified_at' => $target === 'pending' ? null : now(),
                        'verified_by_user_id' => $target === 'pending' ? null : auth()->id(),
                        'rejection_reason' => $target === 'rejected' ? $data['rejection_reason'] : null,
                    ]);
                    activity('supermarket_documents')->performedOn($record)->causedBy(auth()->user())
                        ->withProperties(['verification_status' => $target, 'rejection_reason' => $record->rejection_reason])
                        ->log('supermarket_document_reviewed');
                });
                Notification::make()->title('تم تحديث حالة الوثيقة')->success()->send();
                $this->redirect(SmStoreDocumentResource::getUrl('view', ['record' => $this->record]));
            });

        if ($target === 'rejected') {
            $action->form([Textarea::make('rejection_reason')->label(__('supermarket_admin.form.rejection_reason'))->required()->rows(3)->maxLength(1000)]);
        }

        return $action;
    }
}
