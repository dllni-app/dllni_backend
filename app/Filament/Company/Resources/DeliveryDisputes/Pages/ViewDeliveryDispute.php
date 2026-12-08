<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryDisputes\Pages;

use App\Filament\Company\Resources\DeliveryDisputes\DeliveryDisputeResource;
use App\Models\Dispute;
use App\Models\DisputeMessage;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

final class ViewDeliveryDispute extends ViewRecord
{
    protected static string $resource = DeliveryDisputeResource::class;

    private function mayMessage(): bool
    {
        return auth()->user()?->is_active === true
            && auth()->user()?->can('delivery_disputes.update') === true
            && DeliveryDisputeResource::canView($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add_message')
                ->label(__('delivery_company.disputes.actions.add_message'))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->visible(fn (): bool => $this->mayMessage() && ! $this->record->status->isTerminal())
                ->authorize(fn (): bool => $this->mayMessage())
                ->form([
                    Textarea::make('body')
                        ->label(__('delivery_company.disputes.fields.message_body'))
                        ->required()
                        ->maxLength(5000),
                ])
                ->action(function (array $data): void {
                    $body = is_string($data['body'] ?? null) ? trim($data['body']) : '';
                    if ($body === '' || mb_strlen($body) > 5000) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['body' => __('delivery_company.disputes.fields.message_body')]);
                    }
                    $dispute = \Illuminate\Support\Facades\DB::transaction(function () use ($body): Dispute {
                        abort_unless($this->mayMessage(), 403);
                        $dispute = DeliveryDisputeResource::getEloquentQuery()->lockForUpdate()->findOrFail($this->record->getKey());
                        abort_unless(DeliveryDisputeResource::canView($dispute) && ! $dispute->status->isTerminal(), 403);
                        DisputeMessage::query()->create([
                            'dispute_id' => $dispute->id, 'sender_id' => auth()->id(),
                            'sender_type' => 'user', 'body' => $body,
                        ]);
                        return $dispute;
                    }, 3);

                    Notification::make()
                        ->title(__('delivery_company.disputes.actions.add_message'))
                        ->success()
                        ->send();

                    $this->redirect(DeliveryDisputeResource::getUrl('view', ['record' => $dispute], panel: 'company'));
                }),
        ];
    }
}
