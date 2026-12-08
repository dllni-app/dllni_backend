<x-filament-hub.page-shell>
    @if ($catalogUrl)
        <x-filament::section :heading="__('restaurant_admin.hub.catalog')" icon="heroicon-o-cube">
            <x-filament::button tag="a" :href="$catalogUrl" icon="heroicon-o-cube">{{ __('restaurant_admin.hub.catalog') }}</x-filament::button>
        </x-filament::section>
    @endif
    @if (count($kpis))
        <x-filament::section :heading="__('restaurant_admin.hub.kpis_heading')" icon="heroicon-o-chart-bar">
            <x-filament-hub.kpi-grid columns="sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($kpis as $kpi)
                    <x-filament-hub.kpi-stat
                        :label="$kpi['label']"
                        :value="$kpi['value']"
                        :url="$kpi['url'] ?? null"
                        :tone="$kpi['tone'] ?? 'neutral'"
                        :icon="$kpi['icon']"
                        format-value-as-integer
                        action-emphasis
                    />
                @endforeach
            </x-filament-hub.kpi-grid>
        </x-filament::section>
    @endif

    @if ($canRestaurants || $canDisputes || $canOrders)
        <x-filament::section :heading="__('restaurant_admin.hub.priorities_heading')" icon="heroicon-o-eye">
            <x-filament-hub.lane-grid columns="xl:grid-cols-3">
                @if ($canOrders)
                    <x-filament-hub.priority-column
                        :title="__('restaurant_admin.hub.kpis.attention_orders')"
                        icon="heroicon-o-eye"
                        :items="$priorityOrderRows"
                        :empty-message="__('restaurant_admin.hub.empty_state')"
                    />
                @endif
                @if ($canRestaurants)
                    <x-filament-hub.priority-column
                        :title="__('restaurant_admin.hub.priorities.restaurants')"
                        icon="heroicon-o-building-storefront"
                        :items="$priorityRestaurantRows"
                        :empty-message="__('restaurant_admin.hub.empty_state')"
                    />
                @endif
                @if ($canDisputes)
                    <x-filament-hub.priority-column
                        :title="__('restaurant_admin.hub.priorities.disputes')"
                        icon="heroicon-o-chat-bubble-left-right"
                        :items="$priorityDisputeRows"
                        :empty-message="__('restaurant_admin.hub.empty_state')"
                    />
                @endif
            </x-filament-hub.lane-grid>
        </x-filament::section>
    @endif

    @if (count($checklist))
        <x-filament::section :heading="__('restaurant_admin.hub.checklist.heading')" icon="heroicon-o-clipboard-document-list" collapsible collapsed>
            <x-filament-hub.kpi-grid columns="md:grid-cols-2 xl:grid-cols-3">
                @foreach ($checklist as $item)
                    <x-filament-hub.kpi-stat
                        :label="$item['label']"
                        :value="$item['value']"
                        :url="$item['url']"
                        :tone="$item['tone'] ?? 'neutral'"
                        :icon="$item['icon']"
                        value-size="xl"
                        card-padding="p-4"
                        format-value-as-integer
                    />
                @endforeach
            </x-filament-hub.kpi-grid>
        </x-filament::section>
    @endif

</x-filament-hub.page-shell>
