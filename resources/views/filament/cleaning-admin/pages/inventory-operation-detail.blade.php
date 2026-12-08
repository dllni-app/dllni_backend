<div class="space-y-6">
    <section>
        <h3 class="font-semibold">{{ __('cleaning_inventory_operations.materials') }}</h3>
        @if ($requirements === null)
            <p>{{ __('cleaning_inventory_operations.unavailable') }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-start">
                    <thead><tr>
                        @foreach (['materials', 'required', 'allocated', 'available', 'missing'] as $column)
                            <th class="p-2 text-start">{{ __('cleaning_inventory_operations.'.$column) }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($requirements['lines'] as $line)
                            <tr>
                                <td class="p-2">{{ $line['name'] }}</td>
                                <td class="p-2">{{ $line['required'] }} {{ $line['unit'] }}</td>
                                <td class="p-2">{{ $line['allocated'] }}</td>
                                <td class="p-2">{{ $line['available'] }}</td>
                                <td class="p-2">{{ $line['missing'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <section>
        <h3 class="font-semibold">{{ __('cleaning_inventory_operations.equipment') }}</h3>
        @foreach ($record->inventoryEquipmentReservations as $reservation)
            <div class="flex justify-between gap-2 py-2">
                <span>{{ $reservation->equipment?->name }} · {{ $reservation->equipment?->asset_code }}</span>
                <span>{{ __('cleaning_inventory_operations.asset_state.'.$reservation->status) }}</span>
            </div>
        @endforeach
    </section>
</div>
