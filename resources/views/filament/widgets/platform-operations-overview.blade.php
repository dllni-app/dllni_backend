<div class="space-y-6">
    @if ($alerts !== null || $urgentSupport !== null)
        <div class="grid gap-2 md:grid-cols-2">
            @if ($urgentSupport !== null)
                <x-filament-hub.workflow-link label="بلاغات عاجلة" icon="heroicon-o-lifebuoy" :url="$urgentSupport['url']"
                    :badge="(string) $urgentSupport['count']" :tone="$urgentSupport['count'] > 0 ? 'danger' : 'neutral'" action-emphasis />
            @endif
            @if ($alerts !== null)
                <x-filament-hub.workflow-link label="تنبيهات النظام المفتوحة" icon="heroicon-o-bell" :url="$alerts['url']"
                    :badge="(string) $alerts['count']" :tone="$alerts['count'] > 0 ? 'warning' : 'neutral'" action-emphasis />
            @endif
        </div>
    @endif

    @if (empty($sections))
        <x-filament-hub.empty-state message="لا توجد أقسام تشغيلية متاحة ضمن صلاحيات هذا الحساب." />
    @else
        <x-filament::section heading="تحتاج متابعة" icon="heroicon-o-eye">
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ($sections as $section)
                    @if ($section['attentionCount'] > 0)
                        <x-filament-hub.queue-card :title="$section['title']" :icon="$section['icon']" :count="$section['attentionCount']"
                            :items="$section['items']" :url="$section['attentionUrl']"
                            empty-message="لا توجد حالات تحتاج متابعة حالياً." />
                    @endif
                @endforeach
            </div>
            @if (! collect($sections)->contains(fn ($section) => $section['attentionCount'] > 0))
                <x-filament-hub.empty-state message="لا توجد حالات تحتاج متابعة في الأقسام المتاحة حالياً." />
            @endif
        </x-filament::section>

        <x-filament::section heading="الأقسام التشغيلية" icon="heroicon-o-squares-2x2">
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ($sections as $section)
                    <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                        <x-filament-hub.workflow-link :label="'فتح قسم '.$section['title']" :url="$section['url']" :icon="$section['icon']" />
                        @if ($section['metrics'] !== [])
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                @foreach ($section['metrics'] as $metric)
                                    <x-filament-hub.kpi-stat :label="$metric['label']" :value="$metric['value']"
                                        :url="$metric['url'] ?? null" :tone="$metric['tone'] ?? 'neutral'" :icon="$metric['icon']"
                                        card-padding="p-2" value-size="xl" format-value-as-integer />
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>

    @endif
</div>
