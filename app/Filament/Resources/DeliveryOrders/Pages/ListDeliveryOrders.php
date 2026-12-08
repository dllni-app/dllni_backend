<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\Pages;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Company\Support\OperationalOrders;

final class ListDeliveryOrders extends ListRecords
{
    protected static string $resource = DeliveryOrderResource::class;

    public function getTitle(): string
    {
        return 'طلبات التوصيل';
    }

    public function getTabs(): array
    {
        $tabs = [];
        foreach (['all', 'active', 'attention', 'history'] as $bucket) {
            $tabs[$bucket] = Tab::make(__('delivery_company.workspace.'.$bucket))
                ->modifyQueryUsing(fn (Builder $query): Builder => OperationalOrders::query($query, $bucket));
        }

        return $tabs;
    }
}
