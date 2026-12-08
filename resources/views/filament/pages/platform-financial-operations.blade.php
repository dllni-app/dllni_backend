<x-filament-hub.page-shell>
    <nav aria-label="أقسام المالية" class="flex flex-wrap gap-2">
        <x-filament::button :color="!$this->isDeliveryFocused() && !$this->isMerchantFocused() ? 'primary' : 'gray'"
            wire:click="$set('focus', 'payments')">المدفوعات والاستردادات</x-filament::button>
        <x-filament::button :color="$this->isMerchantFocused() ? 'primary' : 'gray'"
            wire:click="$set('focus', 'merchants')">مالية المطاعم والسوبرماركت</x-filament::button>
        <x-filament::button :color="$this->isDeliveryFocused() ? 'primary' : 'gray'"
            wire:click="$set('focus', 'delivery')">حسابات التوصيل</x-filament::button>
        @if (\App\Filament\Resources\CleaningBookings\CleaningBookingResource::canViewAny() && \App\Filament\Pages\CleaningFinancialReport::canAccess())
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\CleaningFinancialReport::getUrl()">مالية التنظيف</x-filament::button>
        @endif
    </nav>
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

    @if ($this->isDeliveryFocused())
    <x-filament::section heading="نطاق ماليات التوصيل" description="اختيار الشركة والعملة يخص التوصيل فقط؛ لا يغير مؤشرات المطاعم والسوبرماركت ومدفوعات العملاء.">
        @include('filament.delivery.company-filter')
        <label for="delivery-finance-currency" class="text-sm font-medium">عملة حساب التوصيل</label>
        <x-filament::input.wrapper>
            <x-filament::input.select id="delivery-finance-currency" wire:model.live="deliveryCurrency">
                <option value="">كل العملات</option>
                @foreach ($deliveryCurrencies as $currency)
                    <option value="{{ $currency }}">{{ $currency }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </x-filament::section>
    <x-filament::section :heading="__('delivery_company.workspace.reconciliation')">
        <p class="text-sm text-gray-500">{{ __('delivery_company.workspace.reconciliation_help') }}</p>
        <p class="text-sm text-gray-500">فحص جميع السجلات في نطاق الشركة والعملة المختارة، بصرف النظر عن الفترة. فحص القيود المالية يخص حسابات الشركات. قيود المندوبين التاريخية غير المنسوبة لعملة تظهر عند اختيار كل العملات.</p>
        <label for="delivery-reconciliation-issue" class="text-sm font-medium">نوع الملاحظة</label>
        <x-filament::input.wrapper>
            <x-filament::input.select id="delivery-reconciliation-issue" wire:model.live="reconciliationIssue">
                <option value="">كل الملاحظات</option>
                @foreach ($reconciliationIssues as $code)
                    <option value="{{ $code }}">{{ __('delivery_company.reconciliation.'.$code) }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <x-filament::button wire:click="scanDeliveryReconciliation" wire:loading.attr="disabled" size="sm">{{ __('delivery_company.workspace.scan') }}</x-filament::button>
        @if ($deliveryReconciliation !== null)
            <div class="mt-3 space-y-2 text-sm">
                <p>وقت الفحص: {{ $deliveryReconciliation['asOf'] }} — إجمالي الملاحظات: {{ $deliveryReconciliation['total'] }}</p>
                <p>العينة: {{ count($deliveryReconciliation['samples']) }} من {{ $deliveryReconciliation['total'] }} (عرض محدود، الفحص لا يعدّل السجلات)</p>
                @foreach ($deliveryReconciliation['counts'] as $code => $count)
                    <p>{{ __('delivery_company.reconciliation.'.$code) }}: {{ $count }}</p>
                @endforeach
                @foreach ($deliveryReconciliation['samples'] as $sample)
                    <div class="flex flex-wrap justify-between gap-2 border-b border-gray-200 py-2 dark:border-gray-700">
                        <span>{{ __('delivery_company.reconciliation.'.$sample['code']) }} · {{ $sample['label'] }}</span>
                        @if ($sample['url'])
                            <a class="text-primary-600 underline dark:text-primary-400" href="{{ $sample['url'] }}">مراجعة السجل</a>
                        @else
                            <span class="text-xs text-gray-500">تتطلب مراجعة السجل الصلاحية المناسبة</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
    <x-filament::section heading="ماليات التوصيل" description="أرصدة حالية وقيود الفترة المحددة، منفصلة بحسب العملة ونوع صاحب الحساب. لا تمثل أرباح المنصة أو مدفوعات العميل.">
        <div class="grid gap-3 sm:grid-cols-2">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="deliveryOwner" aria-label="نوع صاحب الحساب">
                    <option value="">كل الحسابات</option>
                    <option value="company">شركات التوصيل</option>
                    <option value="driver">المندوبون</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
        @forelse ($delivery as $group)
            <div class="space-y-2">
                <h3 class="font-semibold">{{ match ($group['owner_type']) {
                    \Modules\Delivery\Models\DeliveryCompany::class => 'الشركات',
                    \Modules\Delivery\Models\DeliveryDriver::class => 'المندوبون',
                    default => 'حسابات أخرى',
                } }} — {{ $group['currency'] }}</h3>
                <x-filament-hub.kpi-grid columns="md:grid-cols-2 xl:grid-cols-4">
                    <x-filament-hub.kpi-stat label="مدين (الفترة)" :value="$group['debits'].' '.$group['currency']" />
                    <x-filament-hub.kpi-stat label="دائن (الفترة)" :value="$group['credits'].' '.$group['currency']" />
                    <x-filament-hub.kpi-stat label="الرصيد الحالي" :value="$group['balance'].' '.$group['currency']" />
                    <x-filament-hub.kpi-stat label="حسابات موقوفة" :value="$group['restricted_accounts']" format-value-as-integer tone="danger" />
                </x-filament-hub.kpi-grid>
            </div>
        @empty
            <p class="text-sm text-gray-500">لا توجد حسابات في النطاق المحدد.</p>
        @endforelse
    </x-filament::section>

    @if ($companyFilter !== '')
        <x-filament::section heading="كشف الحسابات" description="أرصدة وحدود حالية حسب الحساب والعملة؛ أول 100 حساب من النطاق المختار، استخدم نوع الحساب والعملة لتضييق العرض.">
            @forelse ($statementAccounts as $account)
                <div class="flex flex-wrap gap-3 justify-between border-b border-gray-200 py-2 text-sm dark:border-gray-700">
                    <span>{{ $account->owner?->name ?? $account->owner?->first_name ?? '—' }} · {{ $account->currency }}</span>
                    <span>الرصيد {{ $account->current_balance }} · الحد {{ $account->financial_limit }} · {{ $account->is_suspended ? 'موقوف' : 'غير موقوف' }}</span>
                </div>
            @empty
                <p>لم يتم تهيئة حساب مالي في النطاق المحدد.</p>
            @endforelse
        </x-filament::section>
    @endif
    <x-filament::section heading="قيود التوصيل" description="إجماليات الفترة أعلاه لا تتأثر بتصفية نوع القيد أو اتجاهه أو اختيار قيد تاريخي بعينه.">
        <div class="grid gap-3 md:grid-cols-3">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="deliveryType" aria-label="نوع القيد">
                    <option value="">كل الأنواع</option>
                    @foreach ($deliveryTypes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="deliveryDirection" aria-label="اتجاه القيد">
                    <option value="">كل الاتجاهات</option>
                    <option value="debit">مدين</option>
                    <option value="credit">دائن</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input type="text" inputmode="numeric" wire:model.live.debounce.500ms="deliveryReference" placeholder="رقم القيد" aria-label="رقم القيد" />
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input type="text" wire:model.live.debounce.500ms="deliveryBusinessReference" maxlength="160" :placeholder="__('delivery_admin.closure.business_reference')" :aria-label="__('delivery_admin.closure.business_reference')" />
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input type="search" wire:model.live.debounce.500ms="deliveryActor" maxlength="100" :placeholder="__('delivery_admin.closure.actor_search')" :aria-label="__('delivery_admin.closure.actor_search')" />
            </x-filament::input.wrapper>
            @if ($this::canExportDeliveryStatement())
                <x-filament::button wire:click="exportDeliveryStatement" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-down-tray">{{ __('delivery_admin.closure.export_statement') }}</x-filament::button>
            @endif
        </div>
        @error('deliveryBusinessReference')
            <p class="text-sm text-danger-600">{{ $message }}</p>
        @enderror
        @if ($deliveryReference !== '')
            <p class="text-sm text-gray-500">البحث عن قيد محدد يشمل السجل التاريخي خارج الفترة المختارة.</p>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b">
                        <th class="p-2 text-start">الوقت</th>
                        <th class="p-2 text-start">الحساب</th>
                        <th class="p-2 text-start">النوع</th>
                        <th class="p-2 text-start">الاتجاه</th>
                        <th class="p-2 text-start">المبلغ</th>
                        <th class="p-2 text-start">الرصيد قبل القيد</th>
                        <th class="p-2 text-start">الرصيد بعد القيد</th>
                        <th class="p-2 text-start">{{ __('delivery_admin.closure.business_reference') }}</th>
                        <th class="p-2 text-start">المنفذ</th>
                        <th class="p-2 text-start">الملاحظة</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentTransactions as $transaction)
                        <tr class="border-b">
                            <td class="p-2">{{ $transaction->created_at?->format('Y-m-d H:i') }}</td>
                            <td class="p-2">{{ $transaction->account?->owner?->name ?? $transaction->account?->owner?->first_name ?? '—' }}</td>
                            <td class="p-2">{{ __('delivery_company.financial.enums.transaction_type.'.$transaction->transaction_type) }}</td>
                            <td class="p-2">{{ $transaction->direction === 'debit' ? 'مدين' : 'دائن' }}</td>
                            <td class="p-2">{{ $transaction->amount }} {{ $transaction->account?->currency }}</td>
                            <td class="p-2">{{ $transaction->balance_before }} {{ $transaction->account?->currency }}</td>
                            <td class="p-2">{{ $transaction->balance_after }} {{ $transaction->account?->currency }}</td>
                            <td class="p-2 break-words">
                                @if ($transactionReferences[$transaction->id]['url'] ?? null)
                                    <a class="text-primary-600 underline" href="{{ $transactionReferences[$transaction->id]['url'] }}">{{ $transactionReferences[$transaction->id]['label'] }}</a>
                                @else
                                    {{ $transactionReferences[$transaction->id]['label'] ?? '—' }}
                                @endif
                            </td>
                            <td class="p-2">{{ $transaction->createdBy?->name ?? '—' }}</td>
                            <td class="p-2 break-words">{{ $transaction->note ?? '—' }}
                                @if ($transaction->transaction_type === 'collection_credit')
                                    <div class="text-xs text-gray-500">{{ __('delivery_admin.collection.fields.evidence_reference') }}: {{ $transaction->settlement_evidence_reference ?? __('delivery_admin.collection.legacy_evidence') }}</div>
                                @endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="p-6 text-center">لا توجد قيود في الفترة المحددة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <x-filament::button color="gray" size="sm" wire:click="$set('deliveryPage', {{ max(1, $recentTransactions->currentPage() - 1) }})" :disabled="$recentTransactions->onFirstPage()">السابق</x-filament::button>
            <span>{{ $recentTransactions->currentPage() }} / {{ $recentTransactions->lastPage() }} — {{ $recentTransactions->total() }} قيد</span>
            <x-filament::button color="gray" size="sm" wire:click="$set('deliveryPage', {{ min($recentTransactions->lastPage(), $recentTransactions->currentPage() + 1) }})" :disabled="!$recentTransactions->hasMorePages()">التالي</x-filament::button>
        </div>
    </x-filament::section>
    @elseif ($this->isMerchantFocused())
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
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $restaurant['settlement_status'] }}</p>
            @if ($restaurant['url'])
                <x-filament-hub.workflow-link label="عرض طلبات المطاعم" :url="$restaurant['url']" />
            @endif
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
        @if ($supermarket['unsnapshotted'] > 0 && $supermarket['url'])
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

    @else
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

    @endif
</x-filament-hub.page-shell>
