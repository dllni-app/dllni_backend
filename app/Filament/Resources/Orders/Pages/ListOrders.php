<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Support\RestaurantOrderAttention;
use Modules\Resturants\Enums\OrderStatus;

final class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    public function getSubheading(): ?string
    {
        return __('restaurant_admin.pages.orders.list');
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('الكل'),
            'active' => Tab::make('قيد التنفيذ')->modifyQueryUsing(fn (Builder $query): Builder => RestaurantOrderAttention::active($query)),
            'attention' => Tab::make('تحتاج متابعة')->modifyQueryUsing(fn (Builder $query): Builder => RestaurantOrderAttention::query($query)),
            'completed' => Tab::make('مكتملة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', OrderStatus::Completed->value)),
            'cancelled' => Tab::make('ملغاة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', OrderStatus::Cancelled->value)),
        ];
    }
}
