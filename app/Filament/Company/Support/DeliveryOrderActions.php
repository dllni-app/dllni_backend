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
        $actions = self::operations(
            fn () => DeliveryOrderResource::getEloquentQuery(),
            fn (string $ability, DeliveryOrder $record): bool => auth()->user()?->can($ability, $record) === true,
        );
        $actions[] = Action::make('open_dispute')
                ->label(__('delivery_company.disputes.actions.open_for_order'))
                ->icon('heroicon-o-exclamation-triangle')
                ->visible(fn (DeliveryOrder $record): bool => DeliveryOrderResource::canView($record) && (auth()->user()?->can('delivery_disputes.create') ?? false))
                ->url(fn (DeliveryOrder $record): string => DeliveryDisputeResource::getUrl('create', [
                    'order' => $record->getKey(),
                ], panel: 'company'));

        return $actions;
    }

    /** Shared mutation presentation; callers supply their own authorized record scope. */
    public static function operations(callable $scope, callable $allows): array
    {
        return [
            RecoverDeliveryAssignmentAction::make($scope, fn (DeliveryOrder $record): bool => $allows('recoverAssignment', $record)),
            Action::make('retry_dispatch')
                ->label(__('delivery_company.orders.actions.retry_dispatch'))
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->authorize(fn (DeliveryOrder $record): bool => $allows('retryDispatch', $record))
                ->visible(fn (DeliveryOrder $record): bool => $allows('retryDispatch', $record)
                    && app(DeliveryOrderService::class)->canRetryDispatch($record))
                ->requiresConfirmation()
                ->action(function (DeliveryOrder $record) use ($scope, $allows): void {
                    $fresh = $scope()->findOrFail($record->id);
                    abort_unless($allows('retryDispatch', $fresh), 403);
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
                        self::refresh($record, $scope);
                    }
                }),
            Action::make('cancel')
                ->label(__('delivery_company.orders.actions.cancel'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->authorize(fn (DeliveryOrder $record): bool => $allows('cancel', $record))
                ->visible(fn (DeliveryOrder $record): bool => $allows('cancel', $record)
                    && app(DeliveryOrderService::class)->canCancel($record))
                ->requiresConfirmation()
                ->form([
                    Textarea::make('cancel_reason')
                        ->label(__('delivery_company.orders.actions.cancel_reason'))
                        ->required()
                        ->maxLength(1000),
                ])
                ->action(function (DeliveryOrder $record, array $data) use ($scope, $allows): void {
                    $fresh = $scope()->findOrFail($record->id);
                    abort_unless($allows('cancel', $fresh), 403);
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
                        self::refresh($record, $scope);
                    }
                }),
        ];
    }

    private static function refresh(DeliveryOrder $record, callable $scope): void
    {
        $fresh = $scope()->findOrFail($record->getKey());
        $record->setRawAttributes($fresh->getAttributes(), true);
        $record->setRelations($fresh->getRelations());
    }
}
