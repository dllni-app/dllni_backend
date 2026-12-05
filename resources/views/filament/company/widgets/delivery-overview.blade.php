<x-filament-widgets::widget wire:poll.30s.visible>
    <div class="space-y-4">
        <x-filament::section compact>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-sm font-medium">{{ __('delivery_company.workspace.company_status') }}</span>
                        <x-filament::badge :color="$this->companyAcceptsWork() ? 'success' : 'warning'">
                            {{ __('delivery_company.workspace.'.($this->companyAcceptsWork() ? 'company_operational' : 'company_restricted')) }}
                        </x-filament::badge>
                    </div>
                    @if ($description = $this->companyStatusDescription())
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ $description }}</p>
                    @endif
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('delivery_company.workspace.last_update') }}: {{ now()->format('H:i:s') }}</span>
            </div>
        </x-filament::section>
        {{ $this->content }}
    </div>
</x-filament-widgets::widget>
