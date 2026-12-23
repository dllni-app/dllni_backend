<x-filament-panels::page>
    @if ($reviewed !== [])
        <x-filament::section>
            <x-slot name="heading">مراجعة التسديد</x-slot>
            <p class="mb-4">سيتم تسجيل تسديد كامل الرصيد لكل عامل من العمال التاليين.</p>
            <div class="space-y-2">
                @foreach ($reviewed as $id => $row)
                    <div class="flex justify-between gap-4 border-b border-gray-200 py-2" wire:key="review-{{ $id }}">
                        <span>{{ $row['name'] }}</span>
                        <strong>{{ number_format((float) $row['amount'], 2) }} {{ config('app.currency', 'SYP') }}</strong>
                    </div>
                @endforeach
            </div>
            <p class="mt-4 font-bold">الإجمالي {{ number_format(array_sum(array_column($reviewed, 'amount')), 2) }} {{ config('app.currency', 'SYP') }}</p>
            <div class="mt-4 flex gap-2">
                <x-filament::button color="success" wire:click="settleSelection" wire:loading.attr="disabled">تأكيد التسديد الجماعي</x-filament::button>
                <x-filament::button color="gray" wire:click="cancelReview">رجوع</x-filament::button>
            </div>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">العمال ذوو الرصيد المستحق</x-slot>
            <div class="space-y-4">
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="ابحث بالاسم أو الهاتف"
                    class="fi-input block w-full rounded-lg border-gray-300 dark:bg-gray-800" />
                <div class="flex flex-wrap gap-2">
                    <x-filament::button color="gray" wire:click="selectPage">تحديد الصفحة</x-filament::button>
                    <x-filament::button color="gray" wire:click="clearSelection">إلغاء التحديد</x-filament::button>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-start">
                        <thead><tr class="border-b"><th class="p-3">تحديد</th><th class="p-3">العامل</th><th class="p-3">الرصيد المستحق</th></tr></thead>
                        <tbody>
                            @forelse ($workers as $worker)
                                <tr class="border-b border-gray-200" wire:key="worker-{{ $worker->id }}">
                                    <td class="p-3"><input type="checkbox" value="{{ $worker->id }}" wire:model="selected" aria-label="تحديد {{ $worker->user?->name }}" class="rounded" /></td>
                                    <td class="p-3">{{ $worker->user?->name ?? $worker->first_name }}</td>
                                    <td class="p-3">{{ number_format((float) $worker->deposit->debt_balance, 2) }} {{ config('app.currency', 'SYP') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="p-4">لا توجد أرصدة مستحقة.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $workers->links() }}
                @error('selected') <p class="text-danger-600">{{ $message }}</p> @enderror
                <x-filament::button wire:click="reviewSelection" wire:loading.attr="disabled">مراجعة تسديد المحددين</x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
