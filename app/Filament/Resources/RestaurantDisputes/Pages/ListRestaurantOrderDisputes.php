<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantDisputes\Pages;

use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Modules\Resturants\Enums\RestaurantDisputeStatus;

final class ListRestaurantOrderDisputes extends ListRecords
{
    protected static string $resource = RestaurantOrderDisputeResource::class;

    public function getSubheading(): ?string
    {
        return __('restaurant_admin.pages.disputes.list');
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('الكل'),
            'attention' => Tab::make('تحتاج مراجعة')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [RestaurantDisputeStatus::Open->value, RestaurantDisputeStatus::UnderReview->value])),
            'open' => Tab::make('مفتوحة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', RestaurantDisputeStatus::Open->value)),
            'review' => Tab::make('قيد المراجعة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', RestaurantDisputeStatus::UnderReview->value)),
            'history' => Tab::make('السجل')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [RestaurantDisputeStatus::Resolved->value, RestaurantDisputeStatus::Closed->value])),
        ];
    }
}
