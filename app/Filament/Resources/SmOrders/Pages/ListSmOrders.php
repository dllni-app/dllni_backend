<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmOrders\Pages;

use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Filament\Resources\SmOrders\Tables\SmOrdersTable;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Modules\Supermarket\Enums\SmOrderStatus;

final class ListSmOrders extends ListRecords
{
    protected static string $resource = SmOrderResource::class;

    public function getSubheading(): ?string
    {
        return __('supermarket_admin.pages.orders.list');
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('supermarket_admin.tabs.all')),
            'active' => Tab::make(__('supermarket_admin.tabs.active'))->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('status', [SmOrderStatus::Completed->value, SmOrderStatus::Cancelled->value])),
            'attention' => Tab::make(__('supermarket_admin.tabs.attention'))->modifyQueryUsing(fn (Builder $query): Builder => SmOrdersTable::attentionQuery($query)),
            'completed' => Tab::make(__('supermarket_admin.enums.order_status.completed'))->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', SmOrderStatus::Completed->value)),
            'cancelled' => Tab::make(__('supermarket_admin.enums.order_status.cancelled'))->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', SmOrderStatus::Cancelled->value)),
        ];
    }
}
