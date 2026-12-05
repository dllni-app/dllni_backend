<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryDrivers\Pages;

use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Modules\Delivery\Services\DriverManagementService;

final class ViewDeliveryDriver extends ViewRecord
{
    protected static string $resource = DeliveryDriverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit_profile')
                ->label(__('delivery_company.drivers.actions.edit_profile'))
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) === true)
                ->fillForm(fn (): array => $this->record->only(['first_name', 'phone', 'vehicle_type', 'plate_number']))
                ->form([
                    TextInput::make('first_name')->label(__('delivery_company.drivers.fields.first_name'))->required()->maxLength(255),
                    TextInput::make('phone')->label(__('delivery_company.drivers.fields.phone'))->tel()->maxLength(50),
                    TextInput::make('vehicle_type')->label(__('delivery_company.drivers.fields.vehicle_type'))->maxLength(100),
                    TextInput::make('plate_number')->label(__('delivery_company.drivers.fields.plate_number'))->maxLength(50),
                ])
                ->action(function (array $data): void {
                    $driver = DeliveryDriverResource::authorizedDriver((int) $this->record->getKey(), 'update');
                    app(DriverManagementService::class)->updateProfile($driver, $data);
                    \App\Filament\Company\Support\DeliveryDriverActions::refresh($this->record);
                    Notification::make()->title(__('delivery_company.drivers.actions.edit_profile'))->success()->send();
                }),
            \Filament\Actions\ActionGroup::make(\App\Filament\Company\Support\DeliveryDriverActions::make())
                ->button()->label(__('delivery_company.workspace.driver_actions')),
        ];
    }
}
