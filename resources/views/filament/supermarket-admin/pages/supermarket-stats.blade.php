<x-filament-hub.page-shell>
    <x-filament::section :heading="__('supermarket_admin.stats.summary_heading')" :description="__('supermarket_admin.stats.summary_description')">
        <x-filament-hub.filter-toolbar
            search-model="search"
            :search-placeholder="__('supermarket_admin.stats.store')"
            range-model="dateRange"
            :range-options="$filterOptions['range']"
        />

        <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-filament-hub.kpi-stat :label="__('supermarket_admin.stats.summary.total_orders')" :value="$summary['totalOrders']" format-value-as-integer />
            <x-filament-hub.kpi-stat :label="__('supermarket_admin.stats.summary.total_revenue')" :value="$summary['totalRevenue']" value-format="currency" />
            <x-filament-hub.kpi-stat :label="__('supermarket_admin.stats.summary.average_order_value')" :value="$summary['averageOrderValue']" value-format="currency" />
            <x-filament-hub.kpi-stat :label="__('supermarket_admin.stats.summary.tracked_stores')" :value="$summary['trackedStores']" format-value-as-integer />
        </div>
    </x-filament::section>

    <x-filament::section :heading="__($byDay ? 'supermarket_admin.stats.daily_heading' : 'supermarket_admin.stats.store_heading')">
        <div class="mb-4 flex flex-wrap gap-2">
            <x-filament::button size="sm" :color="$byDay ? 'gray' : 'primary'" wire:click="$set('groupBy', 'store')">{{ __('supermarket_admin.stats.group_by_store') }}</x-filament::button>
            <x-filament::button size="sm" :color="$byDay ? 'primary' : 'gray'" wire:click="$set('groupBy', 'day')">{{ __('supermarket_admin.stats.group_by_day') }}</x-filament::button>
        </div>
        @if ($dailyStats->isEmpty())
            <x-filament-hub.empty-state :message="__('supermarket_admin.stats.empty_daily')" />
        @else
            <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-800/50">
                        <tr>
                            <th class="p-3 text-start">{{ __('supermarket_admin.stats.store') }}</th>
                            @if ($byDay)<th class="p-3 text-start">{{ __('supermarket_admin.stats.date') }}</th>@endif
                            <th class="p-3 text-start">{{ __('supermarket_admin.stats.orders_count') }}</th>
                            <th class="p-3 text-start">{{ __('supermarket_admin.stats.revenue') }}</th>
                            <th class="p-3 text-start">{{ __('supermarket_admin.stats.average_order_value') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($dailyStats as $stat)
                            <tr>
                                <td class="p-3">
                                    @if ($canViewStores)
                                        <a class="text-primary-600 hover:underline" href="{{ \App\Filament\Resources\SmStores\SmStoreResource::getUrl('view', ['record' => $stat->store_id]) }}">{{ $stat->store_name }}</a>
                                    @else
                                        {{ $stat->store_name }}
                                    @endif
                                </td>
                                @if ($byDay)<td class="p-3">{{ $stat->date }}</td>@endif
                                <td class="p-3">{{ \App\Filament\Support\AdminUiFormatter::formatNumber((int) $stat->orders_count, 0) }}</td>
                                <td class="p-3">{{ \App\Filament\Support\AdminUiFormatter::formatCurrency((float) $stat->orders_revenue) }}</td>
                                <td class="p-3">{{ \App\Filament\Support\AdminUiFormatter::formatCurrency((float) $stat->orders_revenue / max(1, (int) $stat->orders_count)) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4 flex items-center justify-between gap-2">
                <x-filament::button size="sm" color="gray" :disabled="$dailyStats->onFirstPage()" wire:click="$set('reportPage', {{ max(1, $dailyStats->currentPage() - 1) }})">{{ __('pagination.previous') }}</x-filament::button>
                <span class="text-sm">{{ $dailyStats->currentPage() }} / {{ $dailyStats->lastPage() }}</span>
                <x-filament::button size="sm" color="gray" :disabled="! $dailyStats->hasMorePages()" wire:click="$set('reportPage', {{ $dailyStats->currentPage() + 1 }})">{{ __('pagination.next') }}</x-filament::button>
            </div>
        @endif
    </x-filament::section>
</x-filament-hub.page-shell>
