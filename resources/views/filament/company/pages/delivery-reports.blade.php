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

    @include('filament.delivery.report-body')
</x-filament-panels::page>
