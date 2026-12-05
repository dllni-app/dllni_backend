<?php

declare(strict_types=1);

namespace App\Filament\Company\Support;

use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Resources\DeliveryDisputes\DeliveryDisputeResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use InvalidArgumentException;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryOrderService;

final class DeliveryOrderActions
{
    public static function make(): array
    {
        return [
            RecoverDeliveryAssignmentAction::make(fn () => DeliveryOrderResource::getEloquentQuery()),
            Action::make('open_dispute')
                ->label(__('delivery_company.disputes.actions.open_for_order'))
                ->icon('heroicon-o-exclamation-triangle')
                ->visible(fn (DeliveryOrder $record): bool => DeliveryOrderResource::canView($record) && (auth()->user()?->can('delivery_disputes.create') ?? false))
                ->url(fn (DeliveryOrder $record): string => DeliveryDisputeResource::getUrl('create', [
                    'order' => $record->getKey(),
                ], panel: 'company')),
            Action::make('retry_dispatch')
                ->label(__('delivery_company.orders.actions.retry_dispatch'))
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (DeliveryOrder $record): bool => auth()->user()?->can('retryDispatch', $record) === true
                    && app(DeliveryOrderService::class)->canRetryDispatch($record))
                ->requiresConfirmation()
                ->action(function (DeliveryOrder $record): void {
                    $fresh = DeliveryOrderResource::getEloquentQuery()->findOrFail($record->id);
                    abort_unless(auth()->user()?->can('retryDispatch', $fresh), 403);
                    try {
                        app(DeliveryOrderService::class)->retryDispatch($fresh, auth()->id());
                        Notification::make()
                            ->title(__('delivery_company.orders.actions.retry_dispatch'))
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException|\DomainException $exception) {
                        Notification::make()
                            ->title(\App\Filament\Support\AdminExceptionMessage::forUser($exception))
                            ->danger()
                            ->send();
                    } finally {
                        self::refresh($record);
                    }
                }),
            Action::make('cancel')
                ->label(__('delivery_company.orders.actions.cancel'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (DeliveryOrder $record): bool => auth()->user()?->can('cancel', $record) === true
                    && app(DeliveryOrderService::class)->canCancel($record))
                ->requiresConfirmation()
                ->form([
                    Textarea::make('cancel_reason')
                        ->label(__('delivery_company.orders.actions.cancel_reason'))
                        ->required()
                        ->maxLength(1000),
                ])
                ->action(function (DeliveryOrder $record, array $data): void {
                    $fresh = DeliveryOrderResource::getEloquentQuery()->findOrFail($record->id);
                    abort_unless(auth()->user()?->can('cancel', $fresh), 403);
                    try {
                        if (! app(DeliveryOrderService::class)->canCancel($fresh)) {
                            throw new InvalidArgumentException(__('delivery_company.workspace.recovery_unavailable'));
                        }
                        $cancelled = app(DeliveryOrderService::class)->cancel(
                            $fresh,
                            (string) $data['cancel_reason'],
                            auth()->id(),
                        );
                        if ($cancelled->status !== 'cancelled') {
                            throw new InvalidArgumentException(__('delivery_company.workspace.recovery_unavailable'));
                        }
                        Notification::make()
                            ->title(__('delivery_company.orders.actions.cancel'))
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException|\DomainException $exception) {
                        Notification::make()
                            ->title(\App\Filament\Support\AdminExceptionMessage::forUser($exception))
                            ->danger()
                            ->send();
                    } finally {
                        self::refresh($record);
                    }
                }),
        ];
    }

    private static function refresh(DeliveryOrder $record): void
    {
        $fresh = DeliveryOrderResource::getEloquentQuery()->findOrFail($record->getKey());
        $record->setRawAttributes($fresh->getAttributes(), true);
        $record->setRelations($fresh->getRelations());
    }
}
