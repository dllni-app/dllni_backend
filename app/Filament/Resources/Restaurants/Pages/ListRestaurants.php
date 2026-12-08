<?php

declare(strict_types=1);

namespace App\Filament\Resources\Restaurants\Pages;

use App\Filament\Resources\Restaurants\RestaurantResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Actions\Action;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Resources\RestaurantOwners\RestaurantOwnerResource;

final class ListRestaurants extends ListRecords
{
    protected static string $resource = RestaurantResource::class;

    public function getSubheading(): ?string
    {
        return __('restaurant_admin.pages.restaurants.list');
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('owners')->label('مالكو المطاعم')
            ->visible(fn (): bool => RestaurantOwnerResource::canViewAny())
            ->url(fn (): string => RestaurantOwnerResource::getUrl('index'))];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('الكل'),
            'enabled' => Tab::make('مفعّلة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_active', true)->where(fn (Builder $s): Builder => $s->whereNull('suspension_until')->orWhere('suspension_until', '<=', now()))),
            'suspended' => Tab::make('موقوفة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('suspension_until', '>', now())),
            'disabled' => Tab::make('غير مفعّلة')->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_active', false)->where(fn (Builder $s): Builder => $s->whereNull('suspension_until')->orWhere('suspension_until', '<=', now()))),
        ];
    }
}
