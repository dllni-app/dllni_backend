<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryDrivers\Pages;

use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListDeliveryDrivers extends ListRecords
{
    protected static string $resource = DeliveryDriverResource::class;

    public function mount(): void
    {
        // Preserve previously generated driver KPI bookmarks.
        if (! request()->query->has('filters') && blank($this->tableFilters)) {
            $value = data_get(request()->query('tableFilters', []), 'effective_status.value');
            if (in_array($value, ['available', 'busy', 'offline', 'restricted', 'inactive'], true)) {
                $this->tableFilters = ['effective_status' => ['value' => $value]];
            }
        }
        parent::mount();
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('delivery_company.drivers.actions.create')),
        ];
    }
}
