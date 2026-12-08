<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantOwners\Pages;

use App\Filament\Resources\RestaurantOwners\RestaurantOwnerResource;
use Filament\Actions\CreateAction;
use Filament\Actions\Action;
use App\Filament\Resources\Restaurants\RestaurantResource;
use Filament\Resources\Pages\ListRecords;

final class ListRestaurantOwners extends ListRecords
{
    protected static string $resource = RestaurantOwnerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('restaurants')->label('المطاعم')->visible(fn (): bool => RestaurantResource::canViewAny())
                ->url(fn (): string => RestaurantResource::getUrl('index')),
            CreateAction::make(),
        ];
    }
}
