<x-filament-panels::page>
    <x-filament::section heading="نطاق التقرير">
        @include('filament.delivery.company-filter')
        <div class="mt-3 grid gap-3 md:grid-cols-2">
            <div>
                <label for="delivery-report-period" class="text-sm font-medium">{{ __('delivery_company.reports.filters.period') }}</label>
                <select id="delivery-report-period" wire:model.live="periodDays" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                    @foreach ($this->periodOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="delivery-report-source" class="text-sm font-medium">مصدر الطلب</label>
                <select id="delivery-report-source" wire:model.live="sourceFilter" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                    <option value="">جميع المصادر</option>
                    <option value="restaurant_order">مطعم</option>
                    <option value="supermarket_order">سوبرماركت</option>
                </select>
            </div>
        </div>
        <p class="mt-3 text-sm text-gray-500">حالة المندوبين الحالية حسب نطاق الشركات، ولا تتغير بحسب فترة التقرير أو مصدر الطلب. النزاعات المفتوحة تشمل الطلبات الأقدم.</p>
        @if (\App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny())
            <x-filament::button tag="a" :href="\App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('index', ['filters' => array_filter(['operation' => ['value' => 'completed_today'], 'company_id' => filled($this->companyFilter) ? ['value' => $this->companyFilter] : null, 'source_type' => filled($this->sourceFilter) ? ['value' => $this->sourceFilter] : null])])" color="gray" size="sm">طلبات اكتملت اليوم</x-filament::button>
        @endif
    </x-filament::section>
    @include('filament.delivery.report-body', ['compact' => true])
    @if (\App\Filament\Pages\PlatformFinancialOperations::canAccess())
        <x-filament::button tag="a" :href="\App\Filament\Pages\PlatformFinancialOperations::getUrl(['focus' => 'delivery', ...(filled($this->companyFilter) ? ['company' => $this->companyFilter, 'owner' => 'company'] : [])])" color="gray" size="sm">عرض ماليات التوصيل حسب العملة</x-filament::button>
    @endif
</x-filament-panels::page>
