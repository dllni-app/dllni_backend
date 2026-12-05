<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryOrders\Pages;

use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Support\OperationalOrders;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

final class ListDeliveryOrders extends ListRecords
{
    protected static string $resource = DeliveryOrderResource::class;

    public function getTabs(): array
    {
        $tabs = [];
        foreach (['all', 'attention', 'active', 'completed_today', 'completed', 'closed'] as $bucket) {
            $tabs[$bucket] = Tab::make(__('delivery_company.workspace.'.$bucket))
                ->modifyQueryUsing(fn (Builder $query): Builder => OperationalOrders::query($query, $bucket));
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('delivery_company.orders.actions.create')),
        ];
    }
}
