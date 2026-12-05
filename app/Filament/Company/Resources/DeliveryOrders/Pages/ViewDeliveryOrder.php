<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryOrders\Pages;

use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Support\DeliveryOrderActions;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;

final class ViewDeliveryOrder extends ViewRecord
{
    protected static string $resource = DeliveryOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionGroup::make(DeliveryOrderActions::make())->button()->label(__('delivery_company.workspace.order_actions'))];
    }
}
