<x-filament-hub.page-shell>
    <x-filament::section :heading="__('restaurant_admin.stats.title')" :description="__('restaurant_admin.stats.order_value_description')">
        <x-filament-hub.filter-toolbar
            search-model="search"
            :search-placeholder="__('restaurant_admin.stats.restaurant')"
            range-model="dateRange"
            :range-options="$filterOptions['range']"
        />
        <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-filament-hub.kpi-stat :label="__('restaurant_admin.stats.summary.total_orders')" :value="$summary['totalOrders']" format-value-as-integer />
            <x-filament-hub.kpi-stat :label="__('restaurant_admin.stats.order_value')" :value="$summary['totalRevenue']" value-format="currency" />
            <x-filament-hub.kpi-stat :label="__('restaurant_admin.stats.summary.average_order_value')" :value="$summary['averageOrderValue']" value-format="currency" />
            <x-filament-hub.kpi-stat :label="__('restaurant_admin.stats.summary.tracked_restaurants')" :value="$summary['trackedRestaurants']" format-value-as-integer />
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('restaurant_admin.stats.restaurant_performance')">
        <div class="mb-4 flex flex-wrap gap-2">
            @foreach (['restaurant' => __('restaurant_admin.stats.by_restaurant'), 'day' => __('restaurant_admin.stats.by_day'), 'month' => __('restaurant_admin.stats.by_month')] as $mode => $label)
                <x-filament::button size="sm" :color="$groupBy === $mode ? 'primary' : 'gray'" wire:click="$set('groupBy', '{{ $mode }}')">{{ $label }}</x-filament::button>
            @endforeach
        </div>
        @if ($rows->isEmpty())
            <x-filament-hub.empty-state :message="__('restaurant_admin.stats.empty_daily')" />
        @else
            <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-800/50">
                        <tr>
                            <th class="p-3 text-start">{{ __('restaurant_admin.stats.restaurant') }}</th>
                            @if ($showPeriod)<th class="p-3 text-start">{{ __('restaurant_admin.stats.date') }}</th>@endif
                            <th class="p-3 text-start">{{ __('restaurant_admin.stats.orders_count') }}</th>
                            <th class="p-3 text-start">{{ __('restaurant_admin.stats.order_value') }}</th>
                            <th class="p-3 text-start">{{ __('restaurant_admin.stats.average_order_value') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="p-3">
                                    @if ($canViewRestaurants)
                                        <a class="text-primary-600 hover:underline" href="{{ \App\Filament\Resources\Restaurants\RestaurantResource::getUrl('view', ['record' => $row->restaurant_id]) }}">{{ $row->restaurant_name }}</a>
                                    @else
                                        {{ $row->restaurant_name }}
                                    @endif
                                </td>
                                @if ($showPeriod)<td class="p-3">{{ $row->period }}</td>@endif
                                <td class="p-3">{{ \App\Filament\Support\AdminUiFormatter::formatNumber((int) $row->orders_count, 0) }}</td>
                                <td class="p-3">{{ \App\Filament\Support\AdminUiFormatter::formatCurrency((float) $row->order_value) }}</td>
                                <td class="p-3">{{ \App\Filament\Support\AdminUiFormatter::formatCurrency((float) $row->average_order_value) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4 flex items-center justify-between gap-2">
                <x-filament::button size="sm" color="gray" :disabled="$rows->onFirstPage()" wire:click="$set('reportPage', {{ max(1, $rows->currentPage() - 1) }})">{{ __('pagination.previous') }}</x-filament::button>
                <span class="text-sm">{{ $rows->currentPage() }} / {{ $rows->lastPage() }}</span>
                <x-filament::button size="sm" color="gray" :disabled="! $rows->hasMorePages()" wire:click="$set('reportPage', {{ $rows->currentPage() + 1 }})">{{ __('pagination.next') }}</x-filament::button>
            </div>
        @endif
    </x-filament::section>
</x-filament-hub.page-shell>
