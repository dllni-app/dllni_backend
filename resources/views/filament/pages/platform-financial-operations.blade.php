<x-filament-hub.page-shell>
    <x-filament::section :heading="__('delivery_company.workspace.reconciliation')">
        <p class="text-sm text-gray-500">{{ __('delivery_company.workspace.reconciliation_help') }}</p>
        <x-filament::button wire:click="scanDeliveryReconciliation" wire:loading.attr="disabled" size="sm">{{ __('delivery_company.workspace.scan') }}</x-filament::button>
        @if ($deliveryReconciliation !== null)
            <div class="mt-3 space-y-2 text-sm">
                <p>{{ $deliveryReconciliation['asOf'] }} — {{ $deliveryReconciliation['total'] }}</p>
                @foreach ($deliveryReconciliation['counts'] as $code => $count)
                    <p>{{ __('delivery_company.reconciliation.'.$code) }}: {{ $count }}</p>
                @endforeach
                @foreach ($deliveryReconciliation['samples'] as $sample)
                    <p>{{ __('delivery_company.reconciliation.'.$sample['code']) }} · {{ $sample['kind'] }} #{{ $sample['id'] }}
                    @if ($sample['kind'] === 'order' && \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny())
                        <a class="text-primary-600 underline" href="{{ \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('view', ['record' => $sample['id']]) }}">{{ __('delivery_company.workspace.active_order') }}</a>
                    @endif
                    </p>
                @endforeach
            </div>
        @endif
    </x-filament::section>
    <x-filament::section heading="الفترة">
        <div class="max-w-xs">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="dateRange">
                    @foreach ($rangeOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
    </x-filament::section>

    <x-filament::section heading="مدفوعات العملاء" description="حالات العمليات المسجلة خلال الفترة، بما فيها العمليات دون مبلغ مستحق. لا تمثل هذه الأعداد تسوية مستحقات مقدمي الخدمة.">
        @if ($customerPayments === null)
            <p class="text-sm">بيانات الدفع الإلكتروني غير متاحة قبل استكمال ترحيل قاعدة البيانات.</p>
        @else
            <x-filament-hub.kpi-grid columns="md:grid-cols-3 xl:grid-cols-6">
                <x-filament-hub.kpi-stat label="عمليات مكتملة بإيصال" :value="$customerPayments['completed']" format-value-as-integer />
                <x-filament-hub.kpi-stat label="بانتظار الدفع" :value="$customerPayments['awaiting_payment']" format-value-as-integer />
                <x-filament-hub.kpi-stat label="مدفوعة بانتظار إنشاء الطلب" :value="$customerPayments['paid_pending_finalization']" format-value-as-integer />
                <x-filament-hub.kpi-stat label="تحتاج مطابقة" :value="$customerPayments['requires_reconciliation']" format-value-as-integer />
                <x-filament-hub.kpi-stat label="استرداد غير مؤكد" :value="$customerPayments['refund_pending']" format-value-as-integer />
                <x-filament-hub.kpi-stat label="استرداد مؤكد" :value="$customerPayments['refund_confirmed']" format-value-as-integer />
            </x-filament-hub.kpi-grid>
            @if ($customerPayments['reconciliation'] !== null)
                @php($reconciliation = $customerPayments['reconciliation'])
                <x-filament::section :heading="__('delivery_company.reconciliation.refund_review')">
                    <p class="text-sm text-gray-500">{{ __('delivery_company.workspace.reconciliation_help') }} ({{ $reconciliation['delivery_refund_review_count'] }})</p>
                    @foreach ($reconciliation['delivery_refund_cases'] as $case)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-2 border-b">
                            <span class="text-sm">{{ $case->section }} · {{ $case->id }} · {{ $case->amount }} (currency #{{ $case->currency_id }})</span>
                            @if (\App\Filament\Pages\PlatformFinancialOperations::canReviewPaymentExceptions())
                                <x-filament::button size="sm" color="gray" wire:click="reviewPaymentException('delivery_checkout', '{{ $case->id }}')" wire:loading.attr="disabled">مراجعة الحالة</x-filament::button>
                            @endif
                        </div>
                    @endforeach
                </x-filament::section>
                <div class="mt-6 space-y-4">
                    <h3 class="text-base font-semibold">مطابقة معاملات شام كاش</h3>
                    <p class="text-sm">المبالغ المطابقة منذ بدء استيراد المعاملات، مفصولة بحسب الحساب والعملة. لا تمثل الرصيد المتاح أو مستحقات مقدمي الخدمة.</p>
                    <x-filament-hub.kpi-grid columns="md:grid-cols-2 xl:grid-cols-4">
                        <x-filament-hub.kpi-stat label="معاملات غير مطابقة" :value="$reconciliation['unmatched']" format-value-as-integer />
                        <x-filament-hub.kpi-stat label="تعارضات المعاملات" :value="$reconciliation['conflicts']" format-value-as-integer />
                        <x-filament-hub.kpi-stat label="استرداد بانتظار المطابقة" :value="$reconciliation['submitted']" format-value-as-integer />
                        <x-filament-hub.kpi-stat label="استرداد يحتاج مراجعة" :value="$reconciliation['refund_review']" format-value-as-integer />
                    </x-filament-hub.kpi-grid>
                    <p class="text-xs">آخر معاملة مستوردة: {{ $reconciliation['last_observation'] ?? 'لا توجد بيانات مستوردة' }}</p>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm text-start">
                            <thead><tr><th class="p-2">مرجع الحساب</th><th class="p-2">العملة</th><th class="p-2">تحصيل مطابق</th><th class="p-2">استرداد مطابق</th></tr></thead>
                            <tbody>
                            @forelse ($reconciliation['totals'] as $total)
                                <tr class="border-t"><td class="p-2">{{ $total['account'] }}</td><td class="p-2">{{ $total['currency'] }}</td><td class="p-2">{{ $total['collected'] }}</td><td class="p-2">{{ $total['refunded'] }}</td></tr>
                            @empty
                                <tr><td class="p-2" colspan="4">لا توجد معاملات مطابقة بعد.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if (\App\Filament\Pages\PlatformFinancialOperations::canReviewPaymentExceptions())
                        <div class="space-y-2">
                            <label for="payment-review-reference" class="text-sm font-medium">مرجع المراجعة المالية</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="payment-review-reference" wire:model="reviewReference" maxlength="120" placeholder="مرجع الحالة أو طلب الدعم" />
                            </x-filament::input.wrapper>
                            @error('reviewReference') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                            <p class="text-xs">إعادة فحص الدليل المسجل فقط. الحالات غير المطابقة تبقى مفتوحة، ولا يتم إرسال أو اعتماد مبالغ يدوياً.</p>
                        </div>
                    @endif
                    <h4 class="text-sm font-semibold">أحدث حالات المعاملات غير المطابقة</h4>
                    @forelse ($reconciliation['cases'] as $case)
                        <div class="border-t py-2 text-sm" dir="ltr">{{ $case->bill_no }} / {{ $case->tran_id }} — {{ $case->amount }} {{ $case->currency_id === 1 ? 'USD' : 'SYP' }} — {{ $case->exception_code ?? $case->state }}</div>
                        @if (\App\Filament\Pages\PlatformFinancialOperations::canReviewPaymentExceptions())
                            <x-filament::button size="sm" color="gray" wire:click="reviewPaymentException('transaction', '{{ $case->id }}')" wire:loading.attr="disabled">مراجعة الدليل</x-filament::button>
                        @endif
                    @empty
                        <p class="text-sm">لا توجد حالات غير مطابقة مسجلة.</p>
                    @endforelse
                    <h4 class="text-sm font-semibold">أحدث حالات الاسترداد غير المؤكدة</h4>
                    @forelse ($reconciliation['refund_cases'] as $case)
                        <div class="border-t py-2 text-sm" dir="ltr">{{ $case->id }} — {{ $case->amount }} {{ $case->currency_id === 1 ? 'USD' : 'SYP' }} — {{ $case->exception_code ?? $case->state }}</div>
                        @if (\App\Filament\Pages\PlatformFinancialOperations::canReviewPaymentExceptions())
                            <x-filament::button size="sm" color="gray" wire:click="reviewPaymentException('refund', '{{ $case->id }}')" wire:loading.attr="disabled">مراجعة الاسترداد</x-filament::button>
                        @endif
                    @empty
                        <p class="text-sm">لا توجد حالات استرداد مرسلة أو قيد المراجعة.</p>
                    @endforelse
                </div>
            @endif
        @endif
    </x-filament::section>

    <x-filament::section heading="المطاعم" description="القيم من settlement snapshot المحفوظة على الطلبات الجديدة؛ كوبون المنصة لا يخفض مستحق المطعم إلا بمقدار التمويل المنسوب للمطعم صراحةً.">
        <x-filament-hub.kpi-grid columns="md:grid-cols-3 xl:grid-cols-5">
            <x-filament-hub.kpi-stat label="طلبات مكتملة" :value="$restaurant['completed_orders']" format-value-as-integer />
            <x-filament-hub.kpi-stat label="إجمالي العميل" :value="$restaurant['customer_total']" />
            <x-filament-hub.kpi-stat label="عمولة المنصة" :value="$restaurant['commission']" tone="info" />
            <x-filament-hub.kpi-stat label="صافي المطاعم" :value="$restaurant['merchant_net']" tone="success" />
            <x-filament-hub.kpi-stat label="تكلفة كوبونات المنصة" :value="$restaurant['platform_coupon_cost']" tone="warning" />
            <x-filament-hub.kpi-stat label="تمويل المطاعم للكوبونات" :value="$restaurant['merchant_coupon_funding']" tone="warning" />
            <x-filament-hub.kpi-stat label="صافي إيراد المنصة" :value="$restaurant['platform_net']" />
            <x-filament-hub.kpi-stat label="رسوم الخدمة" :value="$restaurant['service_fees']" />
            <x-filament-hub.kpi-stat label="طلبات ملغاة" :value="$restaurant['cancelled_orders']" format-value-as-integer tone="warning" />
            <x-filament-hub.kpi-stat label="طلبات تاريخية بدون Snapshot" :value="$restaurant['unsnapshotted']" format-value-as-integer :tone="$restaurant['unsnapshotted'] > 0 ? 'warning' : 'success'" />
        </x-filament-hub.kpi-grid>
        @if ($restaurant['commission_setting_type'] !== null)
            <div class="mt-4 text-sm">
                إعداد العمولة الحالي للطلبات الجديدة:
                <strong>{{ $restaurant['commission_setting_type'] }} / {{ number_format((float) $restaurant['commission_setting_value'], 2) }}</strong>
            </div>
        @endif
        <div class="mt-4">
            <x-filament-hub.workflow-link :label="$restaurant['settlement_status']" :url="$restaurant['url']" tone="info" action-emphasis />
        </div>
    </x-filament::section>

    <x-filament::section heading="السوبرماركت" description="العمولة وصافي المتجر وتمويل Platform Coupons من snapshot محفوظة على كل طلب جديد.">
        <x-filament-hub.kpi-grid columns="md:grid-cols-3 xl:grid-cols-5">
            <x-filament-hub.kpi-stat label="طلبات مكتملة" :value="$supermarket['completed_orders']" format-value-as-integer />
            <x-filament-hub.kpi-stat label="إجمالي العميل" :value="$supermarket['customer_total']" />
            <x-filament-hub.kpi-stat label="عمولة المنصة" :value="$supermarket['commission']" tone="info" />
            <x-filament-hub.kpi-stat label="صافي المتاجر" :value="$supermarket['store_net']" tone="success" />
            <x-filament-hub.kpi-stat label="تكلفة كوبونات المنصة" :value="$supermarket['platform_coupon_cost']" tone="warning" />
            <x-filament-hub.kpi-stat label="تمويل المتاجر للكوبونات" :value="$supermarket['merchant_coupon_funding']" tone="warning" />
            <x-filament-hub.kpi-stat label="صافي إيراد المنصة" :value="$supermarket['platform_net']" />
            <x-filament-hub.kpi-stat label="رسوم الخدمة" :value="$supermarket['service_fees']" />
            <x-filament-hub.kpi-stat label="طلبات تاريخية بدون Snapshot" :value="$supermarket['unsnapshotted']" format-value-as-integer :tone="$supermarket['unsnapshotted'] > 0 ? 'warning' : 'success'" />
        </x-filament-hub.kpi-grid>
        @if ($supermarket['unsnapshotted'] > 0)
            <div class="mt-4">
                <x-filament-hub.workflow-link
                    :label="'طلبات تاريخية بدون financial snapshot: '.$supermarket['unsnapshotted']"
                    :url="$supermarket['url']"
                    tone="warning"
                    action-emphasis
                />
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="التوصيل" description="القيم من Financial Ledger الحالي؛ الرصيد يمثل رصيد الحساب في دفتر التوصيل ولا يتم تفسيره كربح للمنصة.">
        <x-filament-hub.kpi-grid columns="md:grid-cols-2 xl:grid-cols-4">
            <x-filament-hub.kpi-stat label="إجمالي القيود المدينة" :value="$delivery['debits']" />
            <x-filament-hub.kpi-stat label="إجمالي التحصيلات الدائنة" :value="$delivery['credits']" />
            <x-filament-hub.kpi-stat label="أرصدة حسابات الشركات" :value="$delivery['company_balance']" />
            <x-filament-hub.kpi-stat label="حسابات موقوفة" :value="$delivery['suspended_accounts']" format-value-as-integer tone="danger" />
        </x-filament-hub.kpi-grid>
    </x-filament::section>

    <x-filament::section heading="آخر قيود التوصيل">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b">
                        <th class="p-2 text-start">الوقت</th>
                        <th class="p-2 text-start">الحساب</th>
                        <th class="p-2 text-start">النوع</th>
                        <th class="p-2 text-start">الاتجاه</th>
                        <th class="p-2 text-start">المبلغ</th>
                        <th class="p-2 text-start">الرصيد بعد القيد</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentTransactions as $transaction)
                        <tr class="border-b">
                            <td class="p-2">{{ $transaction->created_at?->format('Y-m-d H:i') }}</td>
                            <td class="p-2">{{ $transaction->account?->owner?->name ?? ('#'.($transaction->account_id ?? '—')) }}</td>
                            <td class="p-2">{{ $transaction->transaction_type }}</td>
                            <td class="p-2">{{ $transaction->direction }}</td>
                            <td class="p-2">{{ number_format((float) $transaction->amount, 2) }}</td>
                            <td class="p-2">{{ number_format((float) $transaction->balance_after, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-6 text-center">لا توجد قيود في الفترة المحددة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-hub.page-shell>
