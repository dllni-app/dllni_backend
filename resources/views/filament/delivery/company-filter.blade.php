<div class="grid gap-3 md:grid-cols-2">
    <div>
        <label for="delivery-company-search" class="text-sm font-medium">البحث عن شركة</label>
        <input id="delivery-company-search" type="search" wire:model.live.debounce.400ms="companySearch" maxlength="100" placeholder="اسم الشركة" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900" />
    </div>
    <div>
        <label for="delivery-company-filter" class="text-sm font-medium">نطاق الشركات</label>
        <select id="delivery-company-filter" wire:model.live="companyFilter" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
            <option value="">جميع الشركات</option>
            @foreach ($companyOptions as $id => $label)
                <option value="{{ $id }}">{{ $label }}</option>
            @endforeach
        </select>
        <p class="mt-1 text-xs text-gray-500">تظهر حتى 100 نتيجة؛ ابحث بالاسم للوصول إلى بقية الشركات.</p>
    </div>
</div>
