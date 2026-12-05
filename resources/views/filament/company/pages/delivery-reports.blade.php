<x-filament-panels::page>
    <div class="mb-4">
        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('delivery_company.reports.filters.period') }}
        </label>
        <select
            wire:model.live="periodDays"
            class="mt-1 block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-900"
        >
            @foreach ($this->periodOptions() as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>
    </div>

    @php
        $financial = $report['financial'] ?? [];
        $driverAvailability = $report['driverAvailability'] ?? [];
        $statusCounts = $report['statusCounts'] ?? [];
        $completedPerDay = $report['completedPerDay'] ?? [];
        $maxCompleted = max(1, (int) collect($completedPerDay)->max());
    @endphp
    <x-filament::section :heading="__('delivery_company.workspace.performance')">
        <p class="text-sm text-gray-500">{{ $report['from'] ?? '' }} — {{ $report['through'] ?? '' }}</p>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4 mt-3">
            @foreach (['completed', 'cancelled', 'returned'] as $key)
                <div>
                    <p class="text-sm text-gray-500">{{ __('delivery_company.metrics.'.$key) }}</p>
                    <p class="text-xl font-semibold">{{ $report['performance']['counts'][$key] ?? '—' }}</p>
                </div>
            @endforeach
            <div>
                <p class="text-sm text-gray-500">{{ __('delivery_company.metrics.assignmentRate') }}</p>
                <p class="text-xl font-semibold">{{ isset($report['performance']['assignmentRate']) ? $report['performance']['assignmentRate'].'%' : '—' }}</p>
            </div>
            <div>
                <p class="text-sm text-gray-500">{{ __('delivery_company.metrics.delivery') }}</p>
                <p class="text-xl font-semibold">{{ $report['performance']['durations']['delivery']['averageMinutes'] ?? '—' }} {{ __('delivery_company.units.minutes') }}</p>
                <p class="text-xs text-gray-500">{{ __('delivery_company.metrics.samples') }}: {{ $report['performance']['durations']['delivery']['samples'] ?? 0 }}</p>
            </div>
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('delivery_company.reports.sections.completed_chart')" collapsible>
        @if ($completedPerDay === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.reports.empty_chart') }}</p>
        @else
            <div class="space-y-3">
                @foreach ($completedPerDay as $day => $count)
                    <div>
                        <div class="mb-1 flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                            <span>{{ $day }}</span>
                            <span>{{ $count }}</span>
                        </div>
                        <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                            <div
                                class="h-2 rounded-full bg-primary-500"
                                style="width: {{ round(((int) $count / $maxCompleted) * 100) }}%"
                            ></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        @if ($financial !== [])
        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.reports.cards.due_balance') }}</p>
            <p class="mt-1 text-2xl font-semibold">
                {{ number_format((float) ($financial['currentBalance'] ?? 0), 2) }}
                {{ $financial['currency'] ?? '' }}
            </p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.reports.cards.fees_period') }}</p>
            <p class="mt-1 text-2xl font-semibold">
                {{ number_format((float) ($financial['feesInPeriod'] ?? 0), 2) }}
                {{ $financial['currency'] ?? '' }}
            </p>
        </x-filament::section>
        @endif

        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.reports.cards.open_disputes') }}</p>
            <p class="mt-1 text-2xl font-semibold">{{ (int) ($report['openDisputesCount'] ?? 0) }}</p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.reports.cards.total_disputes') }}</p>
            <p class="mt-1 text-2xl font-semibold">{{ (int) ($report['disputesCount'] ?? 0) }}</p>
        </x-filament::section>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <x-filament::section :heading="__('delivery_company.reports.sections.order_status')" collapsible collapsed>
            @if ($statusCounts === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.reports.empty') }}</p>
            @else
                <div class="space-y-2">
                    @foreach ($statusCounts as $status => $count)
                        <div class="flex items-center justify-between text-sm">
                            <span>{{ $this->statusLabel((string) $status) }}</span>
                            <span class="font-medium">{{ $count }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('delivery_company.reports.sections.driver_availability')" collapsible collapsed>
            <div class="space-y-2 text-sm">
                <div class="flex items-center justify-between">
                    <span>{{ __('delivery_company.drivers.enums.availability.available') }}</span>
                    <span class="font-medium">{{ (int) ($driverAvailability['available'] ?? 0) }}</span>
                </div>
                <div class="flex items-center justify-between">
                    <span>{{ __('delivery_company.drivers.enums.availability.busy') }}</span>
                    <span class="font-medium">{{ (int) ($driverAvailability['busy'] ?? 0) }}</span>
                </div>
                <div class="flex items-center justify-between">
                    <span>{{ __('delivery_company.drivers.enums.availability.offline') }}</span>
                    <span class="font-medium">{{ (int) ($driverAvailability['offline'] ?? 0) }}</span>
                </div>
                <div class="flex items-center justify-between">
                    <span>{{ __('delivery_company.workspace.restricted') }}</span>
                    <span class="font-medium">{{ (int) ($driverAvailability['suspended'] ?? 0) }}</span>
                </div>
                <div class="flex items-center justify-between">
                    <span>{{ __('delivery_company.workspace.inactive') }}</span>
                    <span class="font-medium">{{ (int) ($driverAvailability['inactive'] ?? 0) }}</span>
                </div>
                <div class="flex items-center justify-between border-t border-gray-100 pt-2 dark:border-gray-800">
                    <span>{{ __('delivery_company.reports.fields.total_drivers') }}</span>
                    <span class="font-medium">{{ (int) ($driverAvailability['total'] ?? 0) }}</span>
                </div>
            </div>
        </x-filament::section>
    </div>

    <x-filament::section :heading="__('delivery_company.workspace.more_statistics')" collapsible collapsed>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach (collect($report['performance']['counts'] ?? [])->except(['completed', 'cancelled', 'returned']) as $key => $count)
                <div><p class="text-sm text-gray-500">{{ __('delivery_company.metrics.'.$key) }}</p><p class="text-xl font-semibold">{{ $count }}</p></div>
            @endforeach
            <div><p class="text-sm text-gray-500">{{ __('delivery_company.metrics.returnRate') }}</p><p class="text-xl font-semibold">{{ isset($report['performance']['returnRate']) ? $report['performance']['returnRate'].'%' : '—' }}</p></div>
            @foreach (collect($report['performance']['durations'] ?? [])->except(['delivery']) as $key => $duration)
                <div><p class="text-sm text-gray-500">{{ __('delivery_company.metrics.'.$key) }}</p><p class="text-xl font-semibold">{{ $duration['averageMinutes'] ?? '—' }} {{ __('delivery_company.units.minutes') }}</p><p class="text-xs text-gray-500">{{ __('delivery_company.metrics.samples') }}: {{ $duration['samples'] }}</p></div>
            @endforeach
        </div>
    </x-filament::section>

</x-filament-panels::page>
