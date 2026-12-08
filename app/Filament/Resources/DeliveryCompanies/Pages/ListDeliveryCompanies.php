<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies\Pages;

use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Support\DeliveryWorkEligibility;

final class ListDeliveryCompanies extends ListRecords
{
    protected static string $resource = DeliveryCompanyResource::class;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('delivery_company.workspace.all')),
            'eligible' => Tab::make('مؤهلة للعمل')->modifyQueryUsing(fn (Builder $query): Builder =>
                filled(data_get($this->tableFilters, 'eligible.value')) ? $query : DeliveryWorkEligibility::companyAcceptsWorkQuery($query)),
            'restricted' => Tab::make('غير مؤهلة')->modifyQueryUsing(fn (Builder $query): Builder =>
                filled(data_get($this->tableFilters, 'eligible.value')) ? $query : $query->whereNotIn('delivery_companies.id',
                    DeliveryWorkEligibility::companyAcceptsWorkQuery(DeliveryCompany::query())->select('delivery_companies.id'))),
        ];
    }
}
