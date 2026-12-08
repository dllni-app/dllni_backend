<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmOrderDisputes\Pages;

use App\Filament\Resources\SmOrderDisputes\SmOrderDisputeResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\DB;
use Modules\Supermarket\Enums\SmDisputeStatus;
use Modules\Supermarket\Models\SmOrderDispute;

final class ViewSmOrderDispute extends ViewRecord
{
    protected static string $resource = SmOrderDisputeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->disputeAction('review', 'بدء المراجعة', SmDisputeStatus::UnderReview, [SmDisputeStatus::Open]),
            $this->disputeAction('resolve', 'حل النزاع', SmDisputeStatus::Resolved, [SmDisputeStatus::Open, SmDisputeStatus::UnderReview], true),
            $this->disputeAction('close', 'إغلاق النزاع', SmDisputeStatus::Closed, [SmDisputeStatus::Open, SmDisputeStatus::UnderReview, SmDisputeStatus::Resolved], true),
            $this->disputeAction('reopen', 'إعادة فتح النزاع', SmDisputeStatus::Open, [SmDisputeStatus::Resolved, SmDisputeStatus::Closed]),
        ];
    }

    private function disputeAction(string $name, string $label, SmDisputeStatus $target, array $allowed, bool $terminal = false): Action
    {
        $action = Action::make($name)->label($label)
            ->authorize(fn (): bool => SmOrderDisputeResource::canEdit($this->record))
            ->visible(fn (): bool => in_array($this->record->status, $allowed, true))
            ->requiresConfirmation()
            ->action(function (array $data) use ($target, $allowed, $terminal): void {
                abort_unless(SmOrderDisputeResource::canEdit($this->record), 403);
                DB::transaction(function () use ($data, $target, $allowed, $terminal): void {
                    $record = SmOrderDispute::query()->lockForUpdate()->findOrFail($this->record->getKey());
                    abort_unless(in_array($record->status, $allowed, true), 409);
                    $record->update([
                        'status' => $target,
                        'resolution_notes' => $terminal ? $data['resolution_notes'] : null,
                        'resolved_at' => $terminal ? now() : null,
                        'resolved_by_user_id' => $terminal ? auth()->id() : null,
                    ]);
                    activity('supermarket_disputes')->performedOn($record)->causedBy(auth()->user())
                        ->withProperties(['status' => $target->value, 'resolution_notes' => $record->resolution_notes])
                        ->log('supermarket_dispute_status_changed');
                });
                Notification::make()->title('تم تحديث النزاع')->success()->send();
                $this->redirect(SmOrderDisputeResource::getUrl('view', ['record' => $this->record]));
            });
        if ($terminal) {
            $action->form([Textarea::make('resolution_notes')->label('قرار الإدارة')->required()->rows(4)->maxLength(4000)->default(fn () => $this->record->resolution_notes)]);
        }

        return $action;
    }
}
