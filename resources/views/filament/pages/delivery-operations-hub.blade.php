<x-filament-hub.page-shell>
    @include('filament.delivery.company-filter')
    <div class="flex flex-wrap items-center justify-between gap-3 text-sm text-gray-500 dark:text-gray-400">
        <span>آخر تحديث: {{ $asOf }}</span>
        <x-filament::button wire:click="$refresh" color="gray" icon="heroicon-o-arrow-path" wire:loading.attr="disabled">تحديث</x-filament::button>
    </div>
    <x-filament-hub.kpi-grid columns="md:grid-cols-3">
        @foreach ($overviewKpis as $metric)
            <x-filament-hub.kpi-stat :label="$metric['label']" :value="$metric['value']" :url="$metric['url']" :tone="$metric['tone']" :icon="$metric['icon']" format-value-as-integer />
        @endforeach
    </x-filament-hub.kpi-grid>

    @foreach ($attentionQueues as $queue)
        <x-filament-hub.queue-card :title="$queue['title']" :count="$queue['count']" :items="$queue['items']" :empty-message="$queue['emptyMessage']" :url="$queue['url']" :icon="$queue['icon']" />
    @endforeach
    @if (count($followUps))
        <x-filament-hub.kpi-grid columns="md:grid-cols-2">
            @foreach ($followUps as $item)
                <x-filament-hub.kpi-stat :label="$item['title']" :value="$item['count']" :url="$item['url']" :icon="$item['icon']" tone="warning" format-value-as-integer />
            @endforeach
        </x-filament-hub.kpi-grid>
    @endif

    @if (count($workflowLinks))
        <x-filament::section heading="المتابعة الإدارية" icon="heroicon-o-clipboard-document-list">
            <x-filament-hub.lane-grid columns="md:grid-cols-3">
                @foreach ($workflowLinks as $link)
                    <x-filament-hub.workflow-link :label="$link['label']" :url="$link['url']" :tone="$link['tone']" :icon="$link['icon']" />
                @endforeach
            </x-filament-hub.lane-grid>
        </x-filament::section>
    @endif
</x-filament-hub.page-shell>
