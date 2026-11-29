<x-filament-panels::page>
    <div dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="space-y-6">
        @if (count($this->sections()) > 1)
            <x-filament::tabs :label="__('cleaning_admin.report.title')">
                @foreach ($this->sections() as $key => $label)
                    <x-filament::tabs.item :active="$section === $key" wire:click="selectSection('{{ $key }}')">
                        {{ $label }}
                    </x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>
        @endif
        @if ($section === 'supervisors')
            @include('filament.cleaning-admin.pages.partials.supervisor-cash')
        @else
        @foreach (collect($metrics)->groupBy(fn ($metric) => $metric['scope'] ?? 'balances') as $scope => $sectionMetrics)
            <x-filament::section :heading="__('cleaning_admin.booking_workspace.report_sections.' . $scope)">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($sectionMetrics as $metric)
                @php
                    $tone = $metric['tone'] ?? 'primary';
                    $accent = match ($tone) {
                        'success' => 'text-success-600 dark:text-success-400',
                        'danger' => 'text-danger-600 dark:text-danger-400',
                        'warning' => 'text-warning-600 dark:text-warning-400',
                        default => 'text-primary-600 dark:text-primary-400',
                    };
                @endphp
                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                    <p class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ $metric['label'] }}</p>
                    <p class="mt-2 text-2xl font-extrabold {{ $accent }}">{{ $metric['value'] }}</p>
                    <p class="mt-3 text-xs leading-5 text-gray-400 dark:text-gray-500">{{ $metric['description'] }}</p>
                </div>
            @endforeach
            </div>
            </x-filament::section>
        @endforeach
        @endif
    </div>
</x-filament-panels::page>
