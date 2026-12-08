<?php

declare(strict_types=1);

namespace App\Filament\Resources\MasterProducts\Pages;

use App\Filament\Resources\SmProducts\SmProductResource;
use App\Filament\Resources\SmCategories\SmCategoryResource;
use App\Filament\Resources\SmOffers\SmOfferResource;
use App\Filament\Resources\SmCoupons\SmCouponResource;
use Filament\Actions\ActionGroup;
use App\Filament\Resources\MasterProductCategories\MasterProductCategoryResource;
use App\Filament\Resources\MasterProducts\MasterProductResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListMasterProducts extends ListRecords
{
    protected static string $resource = MasterProductResource::class;

    public function getSubheading(): ?string
    {
        return __('supermarket_admin.pages.master_products.list');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('categories')
                ->label(__('supermarket_admin.hub.master_product_categories'))
                ->url(MasterProductCategoryResource::getUrl('index'))
                ->visible(fn (): bool => MasterProductCategoryResource::canViewAny()),
            ActionGroup::make(array_map(fn (string $resource) => Action::make(class_basename($resource))
                ->label($resource::getNavigationLabel())->url($resource::getUrl('index'))
                ->visible($resource::canViewAny()), [
                    SmProductResource::class,
                    SmCategoryResource::class,
                    SmOfferResource::class,
                    SmCouponResource::class,
                ]))->label('كتالوج المتاجر')->button()->visible(SmProductResource::canViewAny()),
        ];
    }
}
