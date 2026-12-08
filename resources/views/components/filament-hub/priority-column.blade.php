@props([
    'title',
    'items' => [],
    'emptyMessage',
    'icon' => null,
])

<div
    {{ $attributes->class(['rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900']) }}>
    <div class="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white">
        @if (filled($icon))
            <x-filament::icon :icon="$icon" class="h-5 w-5 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
        @endif
        <span>{{ $title }}</span>
    </div>
    <div class="space-y-2 text-sm">
        @forelse ($items as $item)
            <x-filament-hub.link-row :label="$item['label']" :url="$item['url']" :meta="$item['meta'] ?? null" variant="soft" />
        @empty
            <x-filament-hub.empty-state :message="$emptyMessage" />
        @endforelse
    </div>
</div>
