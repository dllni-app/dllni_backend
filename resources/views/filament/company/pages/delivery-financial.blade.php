<x-filament-panels::page>
    @php
        $transactions = $this->transactions();
        $limit = (float) $this->account?->financial_limit;
        $balance = (float) $this->account?->current_balance;
        $utilization = $limit > 0 ? min(100, max(0, 100 * $balance / $limit)) : null;
    @endphp

    <div>
        <label for="company-statement-currency" class="text-sm font-medium">عملة كشف الحساب</label>
        <select id="company-statement-currency" wire:model.live="currency" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
            <option value="">العملة الافتراضية ({{ config('delivery.pricing.default_currency', 'SYP') }})</option>
            @foreach ($this->currencyOptions() as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>
    </div>
    @if ($this->account === null)
        <x-filament::section>
            <p class="text-sm">لم يتم تهيئة حساب مالي للعملة المحددة. العرض لا ينشئ حساباً أو يغير الحدود.</p>
        </x-filament::section>
    @else
    @if ($this->account?->is_suspended)
        <x-filament::section>
            <p class="text-sm font-medium text-danger-600 dark:text-danger-400">
                {{ __('delivery_company.financial.warnings.suspended') }}
                @if ($this->account->suspension_reason)
                    — {{ $this->account->suspension_reason }}
                @endif
            </p>
        </x-filament::section>
    @elseif ($this->isAtOrOverLimit())
        <x-filament::section>
            <p class="text-sm font-medium text-danger-600 dark:text-danger-400">
                {{ __('delivery_company.financial.warnings.at_limit') }}
            </p>
        </x-filament::section>
    @elseif ($this->isNearLimit())
        <x-filament::section>
            <p class="text-sm font-medium text-warning-600 dark:text-warning-400">
                {{ __('delivery_company.financial.warnings.near_limit') }}
            </p>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('delivery_company.financial.sections.summary')">
        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.financial.fields.current_balance') }}</dt>
                <dd class="text-lg font-semibold">
                    {{ number_format((float) $this->account?->current_balance, 2) }}
                    {{ $this->account?->currency }}
                </dd>
            </div>
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.financial.fields.financial_limit') }}</dt>
                <dd class="text-lg font-semibold">
                    {{ $limit > 0 ? number_format($limit, 2).' '.$this->account?->currency : __('delivery_company.workspace.unlimited') }}
                </dd>
            </div>
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.financial.fields.is_suspended') }}</dt>
                <dd class="text-lg font-semibold">
                    {{ $this->account?->is_suspended ? __('cleaning_admin.boolean.yes') : __('cleaning_admin.boolean.no') }}
                </dd>
            </div>
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.workspace.remaining_capacity') }}</dt>
                <dd class="text-lg font-semibold">{{ $limit > 0 ? number_format(max(0, $limit - $balance), 2).' '.$this->account?->currency : __('delivery_company.workspace.unlimited') }}</dd>
            </div>
        </dl>
        @if ($utilization !== null)
            <div class="mt-4 space-y-2">
                <div class="flex justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                    <span>{{ __('delivery_company.workspace.limit_utilization') }}</span>
                    <span>{{ round(100 * $balance / $limit, 1) }}%</span>
                </div>
                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800" role="progressbar" aria-label="{{ __('delivery_company.workspace.limit_utilization') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($utilization) }}">
                    <div class="h-2 rounded-full {{ $this->isAtOrOverLimit() ? 'bg-danger-500' : ($this->isNearLimit() ? 'bg-warning-500' : 'bg-primary-500') }}" style="width: {{ $utilization }}%"></div>
                </div>
            </div>
        @endif
    </x-filament::section>

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <div>
            <label class="text-sm font-medium text-gray-700 dark:text-gray-300">
                {{ __('delivery_company.financial.filters.period') }}
            </label>
            <select wire:model.live="periodDays" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-900">
                @foreach ($this->periodOptions() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="text-sm font-medium text-gray-700 dark:text-gray-300">
                {{ __('delivery_company.financial.filters.type') }}
            </label>
            <select wire:model.live="transactionType" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-900">
                @foreach ($this->transactionTypeOptions() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="text-sm font-medium text-gray-700 dark:text-gray-300">
                {{ __('delivery_company.financial.filters.per_page') }}
            </label>
            <select wire:model.live="perPage" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <option value="25">25</option>
                <option value="50">50</option>
                <option value="100">100</option>
            </select>
        </div>
        <div class="flex items-end">
            <x-filament::button wire:click="exportCsv" icon="heroicon-o-arrow-down-tray" class="w-full justify-center">
                {{ __('delivery_company.financial.actions.export_csv') }}
            </x-filament::button>
        </div>
    </div>

    <x-filament::section :heading="__('delivery_company.financial.sections.ledger')">
        @if ($transactions->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('delivery_company.financial.empty_ledger') }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.created_at') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.transaction_type') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.direction') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.amount') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.balance_before') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.balance_after') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('delivery_company.financial.fields.note') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($transactions as $transaction)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="px-3 py-2 whitespace-nowrap">{{ $transaction->created_at?->format('Y-m-d H:i') }}</td>
                                <td class="px-3 py-2">{{ $this->transactionTypeLabel((string) $transaction->transaction_type) }}</td>
                                <td class="px-3 py-2">{{ $this->directionLabel((string) $transaction->direction) }}</td>
                                <td class="px-3 py-2">{{ $transaction->amount }} {{ $this->account->currency }}</td>
                                <td class="px-3 py-2">{{ $transaction->balance_before }} {{ $this->account->currency }}</td>
                                <td class="px-3 py-2">{{ $transaction->balance_after }} {{ $this->account->currency }}</td>
                                <td class="px-3 py-2">{{ $transaction->note ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($transactions->hasPages())
                <div class="mt-4">
                    {{ $transactions->onEachSide(1)->links() }}
                </div>
            @endif
        @endif
    </x-filament::section>
    @endif
    <x-filament::section :heading="__('delivery_company.workspace.reconciliation')" collapsible collapsed>
        <p class="text-sm text-gray-500">{{ __('delivery_company.workspace.reconciliation_help') }}</p>
        <x-filament::button wire:click="scanReconciliation" wire:loading.attr="disabled" size="sm" color="gray">
            {{ __('delivery_company.workspace.scan') }}
        </x-filament::button>
        @if ($reconciliation !== null)
            <div class="mt-3 space-y-1 text-sm">
                <p>{{ $reconciliation['asOf'] }} — {{ $reconciliation['total'] }}</p>
                @foreach ($reconciliation['counts'] as $code => $count)
                    <p>{{ __('delivery_company.reconciliation.'.$code) }}: {{ $count }}</p>
                @endforeach
                @foreach ($reconciliation['samples'] as $sample)
                    <p class="text-xs">{{ __('delivery_company.reconciliation.'.$sample['code']) }} · {{ $sample['kind'] }} #{{ $sample['id'] }}</p>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
