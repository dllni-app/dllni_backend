<x-filament-hub.page-shell>
    @if ($catalogUrl)
        <x-filament::section>
            <x-filament::button tag="a" :href="$catalogUrl" icon="heroicon-o-cube">
                {{ __('supermarket_admin.master_products') }}
            </x-filament::button>
        </x-filament::section>
    @endif
    @if (count($overviewKpis))
        <x-filament-hub.kpi-grid columns="md:grid-cols-3">
            @foreach ($overviewKpis as $metric)
                <x-filament-hub.kpi-stat
                    :label="$metric['label']"
                    :value="$metric['value']"
                    :hint="$metric['hint'] ?? null"
                    :url="$metric['url'] ?? null"
                    :tone="$metric['tone']"
                    :icon="$metric['icon']"
                    format-value-as-integer
                />
            @endforeach
        </x-filament-hub.kpi-grid>
    @endif

    @if (count($attentionGroups))
        <x-filament::section :heading="__('supermarket_admin.attention.section_title')" icon="heroicon-o-eye">
            @php
                $activeQueues = collect($attentionGroups)->flatMap(fn (array $group): array => $group['queues'])
                    ->filter(fn (array $queue): bool => $queue['count'] > 0);
            @endphp

            @if ($activeQueues->isEmpty())
                <x-filament-hub.empty-state :message="__('supermarket_admin.queues.empty')" />
            @else
                <x-filament-hub.queue-grid>
                    @foreach ($activeQueues as $queue)
                        <x-filament-hub.queue-card
                            :title="$queue['title']"
                            :icon="$queue['icon']"
                            :count="$queue['count']"
                            :items="$queue['items']"
                            :empty-message="$queue['emptyMessage']"
                            :url="$queue['url']"
                        />
                    @endforeach
                </x-filament-hub.queue-grid>
            @endif
        </x-filament::section>
    @endif

</x-filament-hub.page-shell>
