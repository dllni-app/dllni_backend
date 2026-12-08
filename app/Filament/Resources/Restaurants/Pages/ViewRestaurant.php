<?php

declare(strict_types=1);

namespace App\Filament\Resources\Restaurants\Pages;

use App\Filament\Resources\Merchants\Support\MerchantGovernanceActions;
use App\Filament\Resources\Restaurants\RestaurantResource;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\RestaurantProducts\RestaurantProductResource;
use App\Filament\Resources\RestaurantInventoryItems\RestaurantInventoryItemResource;
use App\Filament\Resources\RestaurantOffers\RestaurantOfferResource;
use App\Filament\Resources\RestaurantPromoCodes\RestaurantPromoCodeResource;
use Filament\Resources\Pages\ViewRecord;

final class ViewRestaurant extends ViewRecord
{
    protected static string $resource = RestaurantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('تعديل البيانات الأساسية'),
            MerchantGovernanceActions::restaurant(),
            Action::make('orders')->label('طلبات المطعم')->visible(fn (): bool => OrderResource::canViewAny())
                ->url(fn (): string => OrderResource::getUrl('index', ['filters' => ['restaurant_id' => ['value' => $this->record->getKey()]]])),
            ActionGroup::make([
                ...array_map(fn (array $item): Action => Action::make($item[0])->label($item[1])
                    ->visible(fn (): bool => $item[2]::canViewAny())
                    ->url(fn (): string => $item[2]::getUrl('index', ['filters' => ['restaurant_id' => ['value' => $this->record->getKey()]]])),
                    [
                        ['products', 'المنتجات', RestaurantProductResource::class],
                        ['inventory', 'المخزون', RestaurantInventoryItemResource::class],
                        ['offers', 'العروض', RestaurantOfferResource::class],
                        ['coupons', 'الكوبونات', RestaurantPromoCodeResource::class],
                    ]),
            ])->label('تفاصيل الكتالوج')->button()->visible(fn (): bool => RestaurantProductResource::canViewAny()),
        ];
    }
}
