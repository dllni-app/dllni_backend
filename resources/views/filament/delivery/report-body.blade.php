    @php
        $financial = $report['financial'] ?? [];
        $driverAvailability = $report['driverAvailability'] ?? [];
        $statusCounts = $report['statusCounts'] ?? [];
        $completedPerDay = $report['completedPerDay'] ?? [];
        $maxCompleted = max(1, (int) collect($completedPerDay)->max());
        $compact = $compact ?? false;
    @endphp
    <x-filament::section :heading="__('delivery_company.workspace.performance')">
        <p class="text-sm text-gray-500">{{ $report['from'] ?? '' }} — {{ $report['through'] ?? '' }}</p>
        <div @class(['grid gap-4 mt-3', 'md:grid-cols-3' => $compact, 'sm:grid-cols-2 xl:grid-cols-4' => !$compact])>
            @foreach ($compact ? ['completed'] : ['completed', 'cancelled', 'returned'] as $key)
                <div>
                    <p class="text-sm text-gray-500">{{ __('delivery_company.metrics.'.$key) }}</p>
                    <p class="text-xl font-semibold">{{ $report['performance']['counts'][$key] ?? '—' }}</p>
                </div>
            @endforeach
            <div>
                <p class="text-sm text-gray-500">{{ __('delivery_company.metrics.assignmentRate') }}</p>
                <p class="text-xl font-semibold">{{ isset($report['performance']['assignmentRate']) ? $report['performance']['assignmentRate'].'%' : '—' }}</p>
                @if ($compact)
                    <p class="text-xs text-gray-500">من الطلبات المنشأة خلال الفترة</p>
                @endif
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
        @elseif ($compact)
            <div class="space-y-3">
                <div dir="ltr" role="img" aria-label="عدد الطلبات المكتملة يومياً خلال الفترة المحددة" class="flex h-40 items-end gap-px rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    @foreach ($completedPerDay as $day => $count)
                        <div class="min-w-0 flex-1 rounded-t bg-primary-500" style="height: {{ (int) $count === 0 ? 1 : max(2, round(((int) $count / $maxCompleted) * 100)) }}%; opacity: {{ (int) $count === 0 ? 0.3 : 1 }}" title="{{ $day }}: {{ $count }}"></div>
                    @endforeach
                </div>
                <div dir="ltr" class="flex justify-between text-xs text-gray-500"><bdi>{{ array_key_first($completedPerDay) }}</bdi><bdi>{{ array_key_last($completedPerDay) }}</bdi></div>
                <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <summary class="cursor-pointer text-sm font-medium">عرض البيانات اليومية</summary>
                    <div class="mt-3 max-h-64 overflow-auto">
                        <table class="w-full text-sm">
                            <thead><tr><th scope="col" class="text-start">التاريخ</th><th scope="col" class="text-end">مكتملة</th></tr></thead>
                            <tbody>
                                @foreach ($completedPerDay as $day => $count)
                                    <tr class="border-t border-gray-100 dark:border-gray-800"><td class="py-2"><bdi>{{ $day }}</bdi></td><td class="text-end"><bdi>{{ $count }}</bdi></td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            </div>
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

    @if ($compact)
    <x-filament::section heading="النزاعات والحسابات" collapsible collapsed>
    @endif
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
    @if ($compact)
    </x-filament::section>
    @endif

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
            @foreach (collect($report['performance']['counts'] ?? [])->except($compact ? ['completed'] : ['completed', 'cancelled', 'returned']) as $key => $count)
                <div><p class="text-sm text-gray-500">{{ __('delivery_company.metrics.'.$key) }}</p><p class="text-xl font-semibold">{{ $count }}</p></div>
            @endforeach
            <div><p class="text-sm text-gray-500">{{ __('delivery_company.metrics.returnRate') }}</p><p class="text-xl font-semibold">{{ isset($report['performance']['returnRate']) ? $report['performance']['returnRate'].'%' : '—' }}</p></div>
            @foreach (collect($report['performance']['durations'] ?? [])->except(['delivery']) as $key => $duration)
                <div><p class="text-sm text-gray-500">{{ __('delivery_company.metrics.'.$key) }}</p><p class="text-xl font-semibold">{{ $duration['averageMinutes'] ?? '—' }} {{ __('delivery_company.units.minutes') }}</p><p class="text-xs text-gray-500">{{ __('delivery_company.metrics.samples') }}: {{ $duration['samples'] }}</p></div>
            @endforeach
        </div>
    </x-filament::section>
