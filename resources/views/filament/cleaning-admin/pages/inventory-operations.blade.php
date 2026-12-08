<x-filament-panels::page>
    <div class="flex flex-wrap gap-2">
        @foreach ($this->statuses() as $key => $label)
            <x-filament::button size="sm" :color="$status === $key ? 'primary' : 'gray'" wire:click="selectStatus('{{ $key }}')">
                {{ $label }}
            </x-filament::button>
        @endforeach
    </div>
    {{ $this->table }}
</x-filament-panels::page>
