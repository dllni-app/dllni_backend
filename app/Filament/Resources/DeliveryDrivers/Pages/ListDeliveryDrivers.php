<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDrivers\Pages;

use App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Company\Support\DriverOperationalStatus;
use Modules\Delivery\Support\DeliveryWorkEligibility;

final class ListDeliveryDrivers extends ListRecords
{
    protected static string $resource = DeliveryDriverResource::class;

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(__('delivery_company.workspace.all'))];
        foreach (['available', 'busy', 'restricted'] as $state) {
            $tabs[$state] = Tab::make(DriverOperationalStatus::label($state))
                ->modifyQueryUsing(fn (Builder $query): Builder => filled(data_get($this->tableFilters, 'effective_status.value'))
                    || filled(data_get($this->tableFilters, 'effective_available.value'))
                    ? $query : DeliveryWorkEligibility::driverStatusQuery($query, $state, null));
        }
        return $tabs;
    }

    public function getTitle(): string
    {
        return 'مندوبي التوصيل';
    }
}
