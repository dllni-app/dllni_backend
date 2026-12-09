<x-filament-hub.page-shell>
    <x-filament::section :heading="__('cleaning_settings.pricing.section')">
        <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">{{ __('cleaning_settings.pricing.description') }}</p>

        <div class="grid gap-4 md:grid-cols-2">
<label class="flex flex-col gap-1">
                <span class="text-sm">{{ __('cleaning_settings.pricing.minimum_order_price') }}</span>
                <input type="number" min="0" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="cleaningMinimumOrderPrice">
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_settings.pricing.minimum_order_price_hint') }}</span>
                @error('cleaningMinimumOrderPrice') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
            </label>
        </div>

        <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">تتم إدارة أنواع الغرف وأيقوناتها وسعر ساعة الحوسة وسعر ساعة التعزيل والدقائق المقترحة لكل حجم من صفحة «أنواع الغرف وأسعار الساعة» في كتالوج التنظيف. السعر النهائي لكل غرفة = الساعات المختارة × سعر الساعة المقابل.</p>
    </x-filament::section>

    <x-filament::section heading="حصة الإدارة من الخدمة" description="حدد نسبة الإدارة مرة واحدة. تُخصم من سعر الخدمة المحدد في الكتالوج، ولا تُضاف إلى فاتورة العميل.">
        @php
            $examplePrice = 400;
            $exampleCommission = round($examplePrice * min(100, max(0, $defaultCommissionRate)) / 100, 2);
        @endphp
        <div class="grid gap-5 lg:grid-cols-2 lg:items-start">
            <label class="flex flex-col gap-2">
                <span class="text-sm font-medium">نسبة الإدارة</span>
                <x-filament::input.wrapper suffix="%">
                    <x-filament::input type="number" min="0" max="100" step="0.01" wire:model.live.debounce.300ms="defaultCommissionRate" />
                </x-filament::input.wrapper>
                <span class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">تنطبق على أجور خدمات التنظيف والإشراف. مواد التنظيف لا تدخل في عمولة العامل.</span>
                @error('defaultCommissionRate') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
            </label>
            <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-white/5">
                <div class="mb-3 flex items-center justify-between gap-2">
                    <span class="text-sm font-medium">مثال توضيحي لكل 400 ل.س</span>
                    <span class="text-xs text-gray-500 dark:text-gray-400">للتوضيح فقط</span>
                </div>
                <div class="mb-3 flex h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" aria-hidden="true">
                    <div class="bg-primary-500" style="width: {{ min(100, max(0, $defaultCommissionRate)) }}%"></div>
                </div>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">حصة الإدارة</dt><dd class="font-medium tabular-nums">{{ number_format($exampleCommission, 2) }} ل.س</dd></div>
                    <div class="flex justify-between gap-3"><dt>صافي العامل</dt><dd class="font-semibold tabular-nums">{{ number_format($examplePrice - $exampleCommission, 2) }} ل.س</dd></div>
                    <div class="flex justify-between gap-3 border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>سعر الخدمة للعميل</dt><dd class="tabular-nums">400 ل.س</dd></div>
                </dl>
            </div>
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('cleaning_admin.financial.sections.travel_costs')">
        <div class="grid gap-4 md:grid-cols-2">
                <label class="flex flex-col gap-1">
                    <span class="text-sm">{{ __('cleaning_admin.financial.fields.travel_markup_value') }}</span>
                    <div class="flex items-center gap-2">
                        <input type="number" min="0" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="travelMarkupValue">
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.currency.syp') }}</span>
                    </div>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.travel_worker_allowance') }}</span>
                    @error('travelMarkupValue') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
                </label>
        </div>
    </x-filament::section>



    <x-filament::section :heading="__('cleaning_admin.financial.sections.event_assistance')">
        <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
            {{ __('cleaning_admin.financial.hints.event_assistance') }}
        </p>
        <div class="grid gap-4 md:grid-cols-2">
            <label class="flex flex-col gap-1">
                <span class="text-sm">{{ __('cleaning_admin.financial.fields.event_assistance_hourly_rate_per_worker') }}</span>
                <div class="flex items-center gap-2">
                    <input type="number" min="0.01" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="eventAssistanceHourlyRatePerWorker">
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.currency.syp') }}</span>
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.event_assistance_default') }}</span>
                @error('eventAssistanceHourlyRatePerWorker') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
            </label>
        </div>
    </x-filament::section>

    <x-filament::section heading="أجرة الإشراف" description="تعرفة الساعة لمشرف واحد على طلب التنظيف الجماعي، حسب مدة الإشراف وليس عدد العمال.">
        @php
            $supervisorGross = max(0, $supervisorHourlyRate);
            $supervisorCommission = round($supervisorGross * min(100, max(0, $defaultCommissionRate)) / 100, 2);
        @endphp
        <div class="grid gap-5 lg:grid-cols-2 lg:items-start">
            <label class="flex flex-col gap-2">
                <span class="text-sm font-medium">سعر ساعة المشرف للعميل</span>
                <x-filament::input.wrapper suffix="ل.س">
                    <x-filament::input type="number" min="0" step="0.01" wire:model.live.debounce.300ms="supervisorHourlyRate" />
                </x-filament::input.wrapper>
                <span class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">السعر شامل نسبة الإدارة المحددة أعلاه. يُحسب صافي المشرف تلقائياً.</span>
                @error('supervisorHourlyRate') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
            </label>
            <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-white/5">
                <p class="mb-3 text-sm font-medium">توزيع سعر الساعة</p>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">حصة الإدارة</dt><dd class="font-medium tabular-nums">{{ number_format($supervisorCommission, 2) }} ل.س</dd></div>
                    <div class="flex justify-between gap-3"><dt>صافي المشرف</dt><dd class="font-semibold tabular-nums">{{ number_format($supervisorGross - $supervisorCommission, 2) }} ل.س</dd></div>
                    <div class="flex justify-between gap-3 border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>سعر الساعة للعميل</dt><dd class="tabular-nums">{{ number_format($supervisorGross, 2) }} ل.س</dd></div>
                </dl>
            </div>
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('cleaning_admin.financial.sections.time_extension')">
        <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.time_extension') }}</p>
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($extensionRanges as $i => $range)
                <label class="flex flex-col gap-1 rounded-xl border border-gray-200 p-3 dark:border-gray-700"><span class="text-sm font-medium">{{ __('cleaning_admin.financial.extension.range_label', ['start' => $range['start'], 'end' => $range['end']]) }}</span><div class="flex items-center gap-2"><input type="number" min="0" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="extensionRanges.{{ $i }}.price"><span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.currency.syp') }}</span></div>@error('extensionRanges.'.$i.'.price') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror</label>
            @endforeach
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('cleaning_admin.financial.sections.user_cancellation')">
        <div class="grid gap-4 md:grid-cols-2">
            <label class="flex flex-col gap-1">
                <span class="text-sm">{{ __('cleaning_admin.financial.fields.user_cancellation_fee') }}</span>
                <div class="flex items-center gap-2">
                    <input type="number" min="0" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="userCancellationFee">
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.currency.syp') }}</span>
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.user_cancellation_fee') }}</span>
                @error('userCancellationFee') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
            </label>
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('cleaning_admin.financial.sections.worker_finance')">
        <div class="grid gap-4 md:grid-cols-2">
            <label class="flex flex-col gap-1"><span class="text-sm">{{ __('cleaning_admin.financial.fields.minimum_deposit_amount') }}</span><input type="number" min="0" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="minimumDepositAmount"><span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.minimum_deposit_amount') }}</span>@error('minimumDepositAmount') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror</label>
            <label class="flex flex-col gap-1"><span class="text-sm">{{ __('cleaning_admin.financial.fields.allowance_warning_threshold_percent') }}</span><input type="number" min="0" max="100" step="0.01" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="allowanceWarningThresholdPercent"><span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.allowance_warning_threshold_percent') }}</span>@error('allowanceWarningThresholdPercent') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror</label>
            <label class="flex flex-col gap-1"><span class="text-sm">{{ __('cleaning_admin.financial.fields.trust_reject_after_accept_penalty') }}</span><input type="number" min="0" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="trustRejectAfterAcceptPenalty"><span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.trust_reject_after_accept_penalty') }}</span>@error('trustRejectAfterAcceptPenalty') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror</label>
            <label class="flex flex-col gap-1"><span class="text-sm">{{ __('cleaning_admin.financial.fields.trust_minimum_for_dispatch') }}</span><input type="number" min="0" max="100" class="fi-input block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800" wire:model.live="trustMinimumForDispatch"><span class="text-xs text-gray-500 dark:text-gray-400">{{ __('cleaning_admin.financial.hints.trust_minimum_for_dispatch') }}</span>@error('trustMinimumForDispatch') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror</label>
        </div>
    </x-filament::section>

    <div class="flex justify-end"><x-filament::button wire:click="save" color="primary">{{ __('cleaning_admin.financial.actions.save') }}</x-filament::button></div>
</x-filament-hub.page-shell>
