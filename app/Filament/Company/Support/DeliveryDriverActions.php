<?php

declare(strict_types=1);

namespace App\Filament\Company\Support;

use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Delivery\Enums\DeliverySuspensionReason;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Services\DriverManagementService;

final class DeliveryDriverActions
{
    public static function make(): array
    {
        return [
            Action::make('suspend')
                ->label(__('delivery_company.drivers.actions.suspend'))
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn (DeliveryDriver $record): bool => auth()->user()?->can('suspend', $record) === true
                    && ! $record->is_suspended
                    && $record->is_active && ! DriverOperationalStatus::hasActiveAssignment($record))
                ->requiresConfirmation()
                ->form([
                    Textarea::make('reason')
                        ->label(__('delivery_company.drivers.actions.suspend_reason'))
                        ->default(DeliverySuspensionReason::Manual->value)
                        ->required()
                        ->maxLength(500),
                    DateTimePicker::make('suspended_until')
                        ->label(__('delivery_company.drivers.actions.suspend_until'))->minDate(now()),
                ])
                ->action(function (DeliveryDriver $record, array $data): void {
                    try {
                        app(DriverManagementService::class)->suspend(
                            DeliveryDriverResource::authorizedDriver((int) $record->getKey(), 'suspend'),
                            (string) $data['reason'],
                            filled($data['suspended_until'] ?? null) ? Carbon::parse($data['suspended_until']) : null,
                        );
                        Notification::make()
                            ->title(__('delivery_company.drivers.actions.suspend'))
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title(\App\Filament\Support\AdminExceptionMessage::forUser($exception))->danger()->send();
                    } finally {
                        self::refresh($record);
                    }
                }),
            Action::make('unsuspend')
                ->label(__('delivery_company.drivers.actions.unsuspend'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (DeliveryDriver $record): bool => auth()->user()?->can('unsuspend', $record) === true
                    && $record->is_suspended
                    && $record->suspension_reason !== DeliverySuspensionReason::Financial->value)
                ->requiresConfirmation()
                ->action(function (DeliveryDriver $record): void {
                    try {
                        app(DriverManagementService::class)->unsuspend(DeliveryDriverResource::authorizedDriver((int) $record->getKey(), 'unsuspend'));
                        Notification::make()
                            ->title(__('delivery_company.drivers.actions.unsuspend'))
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title(\App\Filament\Support\AdminExceptionMessage::forUser($exception))->danger()->send();
                    } finally {
                        self::refresh($record);
                    }
                }),
            Action::make('activate')
                ->label(__('delivery_company.drivers.actions.activate'))
                ->icon('heroicon-o-play')
                ->color('info')
                ->visible(fn (DeliveryDriver $record): bool => auth()->user()?->can('update', $record) === true && ! $record->is_active)
                ->requiresConfirmation()
                ->action(function (DeliveryDriver $record): void {
                    try {
                        app(DriverManagementService::class)->activate(DeliveryDriverResource::authorizedDriver((int) $record->getKey(), 'update'));
                        Notification::make()
                            ->title(__('delivery_company.drivers.actions.activate'))
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title(\App\Filament\Support\AdminExceptionMessage::forUser($exception))->danger()->send();
                    } finally {
                        self::refresh($record);
                    }
                }),
            Action::make('deactivate')
                ->label(__('delivery_company.drivers.actions.deactivate'))
                ->icon('heroicon-o-pause')
                ->color('warning')
                ->visible(fn (DeliveryDriver $record): bool => auth()->user()?->can('update', $record) === true && $record->is_active && ! DriverOperationalStatus::hasActiveAssignment($record))
                ->requiresConfirmation()
                ->action(function (DeliveryDriver $record): void {
                    try {
                        app(DriverManagementService::class)->deactivate(DeliveryDriverResource::authorizedDriver((int) $record->getKey(), 'update'));
                        Notification::make()
                            ->title(__('delivery_company.drivers.actions.deactivate'))
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title(\App\Filament\Support\AdminExceptionMessage::forUser($exception))->danger()->send();
                    } finally {
                        self::refresh($record);
                    }
                }),
        ];
    }

    public static function refresh(DeliveryDriver $record): void
    {
        $fresh = DeliveryDriverResource::getEloquentQuery()->findOrFail($record->getKey());
        $record->setRawAttributes($fresh->getAttributes(), true);
        $record->setRelations($fresh->getRelations());
    }
}
