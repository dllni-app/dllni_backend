<x-filament-hub.page-shell>
    <x-filament-hub.kpi-grid columns="md:grid-cols-2">
        @foreach ($queues as $queue)
            <x-filament-hub.kpi-stat :label="$queue['label']" :value="$queue['value']"
                :url="$queue['url']" tone="neutral" format-value-as-integer />
        @endforeach
    </x-filament-hub.kpi-grid>
    <x-filament::section heading="سجل العمليات">
        <div class="grid gap-2 md:grid-cols-2">
            @if ($canViewKits)
                <x-filament-hub.workflow-link label="تجهيز المواد"
                    :url="\App\Filament\Resources\CleaningMaterialKits\CleaningMaterialKitResource::getUrl('index')" />
            @endif
            @if ($canViewReservations)
                <x-filament-hub.workflow-link label="حجوزات المعدات والعهد"
                    :url="\App\Filament\Resources\CleaningEquipmentReservations\CleaningEquipmentReservationResource::getUrl('index')" />
            @endif
        </div>
    </x-filament::section>
</x-filament-hub.page-shell>
