<x-filament-hub.page-shell>
    @if ($bookings !== null)
        <x-filament-hub.kpi-grid columns="md:grid-cols-3">
            @foreach ($bookings['metrics'] as $metric)
                <x-filament-hub.kpi-stat :label="$metric['label']" :value="$metric['value']"
                    :url="$metric['url'] ?? null" :tone="$metric['tone'] ?? 'neutral'" :icon="$metric['icon']" format-value-as-integer />
            @endforeach
        </x-filament-hub.kpi-grid>
        <x-filament-hub.queue-card
            title="حجوزات تحتاج متابعة"
            icon="heroicon-o-eye"
            :count="$bookings['attentionCount']"
            :items="$bookings['items']"
            :url="$bookings['attentionUrl']"
            empty-message="لا توجد حجوزات تحتاج متابعة حالياً." />
    @endif

    @if ($inventory !== [])
        <x-filament::section heading="المواد والمعدات" icon="heroicon-o-cube">
            <x-filament-hub.kpi-grid columns="md:grid-cols-2">
                @foreach ($inventory as $metric)
                    <x-filament-hub.kpi-stat :label="$metric['label']" :value="$metric['value']"
                        :url="$metric['url']" :tone="$metric['tone']" :icon="$metric['icon']" format-value-as-integer />
                @endforeach
            </x-filament-hub.kpi-grid>
        </x-filament::section>
    @endif

    @if ($alerts !== null)
        <x-filament-hub.queue-card
            title="تنبيهات التنظيف المفتوحة"
            icon="heroicon-o-bell"
            :count="$alerts['count']" :items="$alerts['items']" :url="$alerts['url']"
            empty-message="لا توجد تنبيهات مفتوحة حالياً." />
    @endif

    @if ($links !== [])
        <x-filament::section heading="الانتقال إلى" icon="heroicon-o-squares-2x2">
            <div class="grid gap-2 md:grid-cols-2">
                @foreach ($links as $link)
                    <x-filament-hub.workflow-link :label="$link['label']" :url="$link['url']" :icon="$link['icon']" />
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-hub.page-shell>
