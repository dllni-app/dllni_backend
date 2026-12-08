<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmStores\Pages;

use App\Filament\Resources\Merchants\Support\MerchantGovernanceActions;
use App\Filament\Resources\SmCategories\SmCategoryResource;
use App\Filament\Resources\SmCoupons\SmCouponResource;
use App\Filament\Resources\SmOffers\SmOfferResource;
use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Filament\Resources\SmProducts\SmProductResource;
use App\Filament\Resources\SmStores\SmStoreResource;
use App\Filament\Resources\SmStoreTrustLogs\SmStoreTrustLogResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;

final class ViewSmStore extends ViewRecord
{
    protected static string $resource = SmStoreResource::class;

    protected function getHeaderActions(): array
    {
        $links = [];
        foreach ([
            SmOrderResource::class,
            SmStoreTrustLogResource::class,
            SmProductResource::class,
            SmCategoryResource::class,
            SmOfferResource::class,
            SmCouponResource::class,
        ] as $resource) {
            if ($resource::canViewAny()) {
                $links[] = Action::make(class_basename($resource))->label($resource::getNavigationLabel())
                    ->url(fn (): string => $resource::getUrl('index', ['filters' => ['store_id' => ['value' => $this->record->getKey()]]]));
            }
        }

        return [
            MerchantGovernanceActions::store(),
            ActionGroup::make($links)->label('سجلات المتجر')->icon('heroicon-o-rectangle-stack')->button()->visible($links !== []),
        ];
    }
}
