@php
    $definitions = [
        [\App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource::class, 'العقارات'],
        [\App\Filament\Resources\CleaningRoomTypes\CleaningRoomTypeResource::class, 'الغرف وأسعار الساعة'],
        [\App\Filament\Resources\CleaningEventTypes\CleaningEventTypeResource::class, 'المناسبات'],
    ];
@endphp
<x-filament::tabs label="تعريفات الحجز" class="cleaning-definition-tabs">
    @foreach ($definitions as [$resource, $label])
        @if ($resource::canViewAny())
            <x-filament::tabs.item tag="a" :href="$resource::getUrl('index')"
                :active="request()->routeIs($resource::getRouteBaseName().'.*')">
                {{ $label }}
            </x-filament::tabs.item>
        @endif
    @endforeach
</x-filament::tabs>
