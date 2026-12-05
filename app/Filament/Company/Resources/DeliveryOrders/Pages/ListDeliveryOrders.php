<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryOrders\Pages;

use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Support\OperationalOrders;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

final class ListDeliveryOrders extends ListRecords
{
    protected static string $resource = DeliveryOrderResource::class;

    public function mount(): void
    {
        // Filament exposes activeTab as "tab" in URLs. Accept old bookmarks
        // only for known buckets, without overriding a canonical URL.
        $legacy = request()->query('activeTab');
        if (! request()->query->has('tab') && blank($this->activeTab)
            && in_array($legacy, ['active', 'attention', 'history', 'all', 'completed_today', 'completed', 'closed'], true)) {
            $this->activeTab = $legacy;
        }
        parent::mount();
    }

    public function getTabs(): array
    {
        $tabs = [];
        foreach (['active', 'attention', 'history', 'all'] as $bucket) {
            $tabs[$bucket] = Tab::make(__('delivery_company.workspace.'.$bucket))
                ->modifyQueryUsing(fn (Builder $query): Builder => OperationalOrders::query($query, $bucket));
        }

        // Preserve exact legacy deep links, including the completed-today KPI,
        // without crowding the ordinary tab bar.
        foreach (['completed_today', 'completed', 'closed'] as $bucket) {
            $tabs[$bucket] = Tab::make(__('delivery_company.workspace.'.$bucket))
                ->visible(fn (): bool => $this->activeTab === $bucket)
                ->modifyQueryUsing(fn (Builder $query): Builder => OperationalOrders::query($query, $bucket));
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('delivery_company.orders.actions.create')),
        ];
    }
}
