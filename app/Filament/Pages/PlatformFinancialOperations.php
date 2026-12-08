<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\AdminDeliveryAccess;
use App\Filament\Support\DeliveryCompanyFilter;
use App\Filament\Support\DeliveryFinanceEvidence;
use App\Filament\Support\DeliveryStatement;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\ValidationException;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Enums\DeliveryFinancialTransactionType;
use Modules\Delivery\Services\DeliveryReconciliationService;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Models\RestaurantFinancialSetting;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Enums\SmOrderStatus;
use Modules\Supermarket\Models\SmOrder;

final class PlatformFinancialOperations extends Page
{
    public string $dateRange = '30';

    public string $reviewReference = '';

    #[Url(as: 'focus')]
    public string $focus = '';

    public function isDeliveryFocused(): bool
    {
        return $this->focus === 'delivery'
            || ($this->focus === '' && ($this->companyFilter !== '' || $this->deliveryCurrency !== ''
                || $this->deliveryOwner !== '' || $this->deliveryReference !== ''));
    }

    public function isMerchantFocused(): bool
    {
        return $this->focus === 'merchants';
    }

    public function updatedFocus(): void
    {
        $this->deliveryPage = 1;
        $this->deliveryReconciliation = null;
    }

    #[Url(as: 'currency')]
    public string $deliveryCurrency = '';
    #[Url(as: 'owner')]
    public string $deliveryOwner = '';
    #[Url(as: 'company')]
    public string $companyFilter = '';
    public string $companySearch = '';
    public string $deliveryType = '';
    public string $deliveryDirection = '';
    public string $deliveryBusinessReference = '';
    public string $deliveryActor = '';
    #[Url(as: 'transaction')]
    public string $deliveryReference = '';
    public string $reconciliationIssue = '';
    public int $deliveryPage = 1;

    #[\Livewire\Attributes\Locked]
    public ?array $deliveryReconciliation = null;

    public function scanDeliveryReconciliation(): void
    {
        abort_unless(self::canAccess(), 403);
        $company = DeliveryCompanyFilter::resolve($this->companyFilter);
        $currency = $this->validatedCurrency();
        abort_unless($this->reconciliationIssue === '' || in_array($this->reconciliationIssue, DeliveryReconciliationService::issueCodes(), true), 422);
        $this->deliveryReconciliation = app(DeliveryReconciliationService::class)->scan(
            $company, 100, $currency, $this->reconciliationIssue ?: null);
        $this->deliveryReconciliation['samples'] = DeliveryFinanceEvidence::samples($this->deliveryReconciliation['samples']);
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'ماليات المنصة';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.platform-financial-operations';

    public static function canReviewPaymentExceptions(): bool
    {
        return self::canAccess() && AdminDeliveryAccess::allows('platform_finance.update');
    }

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::finance();
    }

    public static function canAccess(): bool
    {
        return AdminDeliveryAccess::allows('platform_finance.view');
    }

    public function reviewPaymentException(string $kind, string $id): void
    {
        abort_unless(self::canReviewPaymentExceptions(), 403);
        $result = app(\App\Services\Payments\PaymentExceptionReview::class)->review($kind, $id, $this->reviewReference);
        $this->reviewReference = '';
        Notification::make()
            ->title($result['resolved'] ? 'تمت مطابقة الدليل المسجل' : 'تم تسجيل المراجعة، وما زالت الحالة تحتاج إلى دليل')
            ->body('لم يتم إصدار حوالة أو استرداد جديد، ولم يتم اعتماد دفع يدوياً.')
            ->send();
    }

    public function getTitle(): string
    {
        return $this->isDeliveryFocused() ? 'ماليات التوصيل' : 'العمليات المالية للمنصة';
    }

    public function getSubheading(): ?string
    {
        return 'اختر القسم المالي المطلوب لعرض الأرصدة والعمليات المسجلة.';
    }

    public function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);
        abort_unless(in_array($this->focus, ['', 'payments', 'merchants', 'delivery'], true), 422);
        $days = in_array($this->dateRange, ['7', '30', '90'], true) ? (int) $this->dateRange : 30;
        $from = now()->subDays($days - 1)->startOfDay();
        $to = now();

        $data = ['rangeOptions' => ['7' => '7 أيام', '30' => '30 يوم', '90' => '90 يوم']];

        if ($this->isDeliveryFocused()) {
            return $data + $this->deliveryViewData($from, $to);
        }

        if ($this->isMerchantFocused()) {
            return $data + $this->merchantViewData($from, $to);
        }

        return $data + ['customerPayments' => $this->customerPaymentCounts($from, $to)];
    }

    private function deliveryViewData($from, $to): array
    {
        $company = DeliveryCompanyFilter::resolve($this->companyFilter);
        $currency = $this->validatedCurrency();
        $accounts = $this->deliveryAccounts($company, $currency);
        $recentTransactions = $this->deliveryTransactions($accounts, $from, $to)->with(['account.owner', 'createdBy'])
            ->latest('created_at')->latest('id')->paginate(20, ['*'], 'deliveryPage', max(1, $this->deliveryPage));

        return [
            'companyOptions' => DeliveryCompanyFilter::options($this->companySearch, $company),
            'deliveryTypes' => collect(DeliveryFinancialTransactionType::cases())->mapWithKeys(fn ($type) => [$type->value => __('delivery_company.financial.enums.transaction_type.'.$type->value)])->all(),
            'reconciliationIssues' => DeliveryReconciliationService::issueCodes(),
            'delivery' => $this->deliveryTotals($accounts, $from, $to),
            'statementAccounts' => $company === null ? collect() : (clone $accounts)->orderBy('owner_type')->orderBy('currency')->orderBy('id')->limit(100)->with('owner')->get(),
            'deliveryCurrencies' => DeliveryFinancialAccount::query()->distinct()->orderBy('currency')->pluck('currency'),
            'recentTransactions' => $recentTransactions,
            'transactionReferences' => DeliveryStatement::references($recentTransactions->getCollection()),
        ];
    }

    private function merchantViewData($from, $to): array
    {
        $restaurantCompleted = Order::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', OrderStatus::Completed->value);

        $supermarketCompleted = SmOrder::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', SmOrderStatus::Completed->value);

        $restaurantFinancialSetting = RestaurantFinancialSetting::query()
            ->latest('id')
            ->first();

        $restaurantCommissionType = match ($restaurantFinancialSetting?->commission_type) {
            'percent' => 'نسبة مئوية',
            'fixed' => 'مبلغ ثابت',
            default => null,
        };

        $restaurantTotals = $this->merchantTotals($restaurantCompleted, 'merchant_net');
        $supermarketTotals = $this->merchantTotals($supermarketCompleted, 'store_net');

        return [
            'restaurant' => [
                ...$restaurantTotals,
                'cancelled_orders' => Order::query()->whereBetween('created_at', [$from, $to])->where('status', OrderStatus::Cancelled->value)->count(),
                'commission_setting_type' => $restaurantCommissionType,
                'commission_setting_value' => $restaurantFinancialSetting !== null ? (float) $restaurantFinancialSetting->commission_value : null,
                'settlement_status' => $restaurantFinancialSetting !== null
                    ? 'الطلبات الجديدة تحفظ settlement snapshot عند الإنشاء، وتثبت تمويل Platform Coupon لحظة الاستخدام.'
                    : 'لا يوجد RestaurantFinancialSetting حالياً؛ الطلبات الجديدة تحفظ snapshot بعمولة صفر حتى يتم تعريف الإعداد.',
                'url' => OrderResource::canViewAny() ? OrderResource::getUrl('index') : null,
            ],
            'supermarket' => [
                ...$supermarketTotals,
                'url' => SmOrderResource::canViewAny() ? SmOrderResource::getUrl('index') : null,
            ],
        ];
    }

    private function merchantTotals(Builder $query, string $netKey): array
    {
        $totals = $query->toBase()->selectRaw(
            'COUNT(*) AS completed_orders,
            COALESCE(SUM(total_amount), 0) AS customer_total,
            COALESCE(SUM(subtotal), 0) AS subtotal,
            COALESCE(SUM(discount_amount), 0) AS discounts,
            COALESCE(SUM(service_fee), 0) AS service_fees,
            COALESCE(SUM(commission_amount), 0) AS commission,
            COALESCE(SUM(merchant_net_amount), 0) AS merchant_net,
            COALESCE(SUM(platform_coupon_cost), 0) AS platform_coupon_cost,
            COALESCE(SUM(coupon_merchant_funded_amount), 0) AS merchant_coupon_funding,
            COALESCE(SUM(platform_net_revenue), 0) AS platform_net,
            COUNT(CASE WHEN financial_snapshot IS NULL THEN 1 END) AS unsnapshotted'
        )->first();

        return [
            'completed_orders' => (int) $totals->completed_orders,
            'customer_total' => (float) $totals->customer_total,
            'subtotal' => (float) $totals->subtotal,
            'discounts' => (float) $totals->discounts,
            'service_fees' => (float) $totals->service_fees,
            'commission' => (float) $totals->commission,
            $netKey => (float) $totals->merchant_net,
            'platform_coupon_cost' => (float) $totals->platform_coupon_cost,
            'merchant_coupon_funding' => (float) $totals->merchant_coupon_funding,
            'platform_net' => (float) $totals->platform_net,
            'unsnapshotted' => (int) $totals->unsnapshotted,
        ];
    }

    private function deliveryAccounts(?DeliveryCompany $company, ?string $currency): Builder
    {
        abort_unless(in_array($this->deliveryOwner, ['', 'company', 'driver'], true), 422);
        return DeliveryFinancialAccount::query()
            ->when($currency !== null, fn ($query) => $query->where('currency', $currency))
            ->when($company, fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                ->where(fn (Builder $q) => $q->where('owner_type', DeliveryCompany::class)->where('owner_id', $company->id))
                ->orWhere(fn (Builder $q) => $q->where('owner_type', DeliveryDriver::class)->whereIn('owner_id',
                    DeliveryDriver::query()->where('company_id', $company->id)->select('id')))))
            ->when($this->deliveryOwner !== '', fn ($query) => $query->where('owner_type',
                $this->deliveryOwner === 'company' ? DeliveryCompany::class : DeliveryDriver::class));
    }

    private function deliveryTransactions(Builder $accounts, $from, $to): Builder
    {
        abort_unless($this->deliveryType === '' || DeliveryFinancialTransactionType::tryFrom($this->deliveryType) !== null, 422);
        abort_unless(in_array($this->deliveryDirection, ['', 'credit', 'debit'], true), 422);
        $query = DeliveryFinancialTransaction::query()
            ->whereIn('account_id', (clone $accounts)->select('id'))
            ->when($this->deliveryReference === '', fn (Builder $query) => $query->whereBetween('created_at', [$from, $to]))
            ->when($this->deliveryType !== '', fn (Builder $query) => $query->where('transaction_type', $this->deliveryType))
            ->when($this->deliveryDirection !== '', fn (Builder $query) => $query->where('direction', $this->deliveryDirection))
            ->when($this->deliveryReference !== '', fn (Builder $query) => $query->whereKey($this->validatedTransactionId()));
        DeliveryStatement::referenceFilter($query, $this->deliveryBusinessReference);
        return DeliveryStatement::actorFilter($query, $this->deliveryActor);
    }

    public static function canExportDeliveryStatement(): bool
    {
        // Reuse existing explicit finance authority; no new role grants.
        return self::canAccess() && AdminDeliveryAccess::allows('platform_finance.update');
    }

    public function exportDeliveryStatement(): StreamedResponse
    {
        abort_unless(self::canExportDeliveryStatement(), 403);
        $company = DeliveryCompanyFilter::resolve($this->companyFilter);
        $currency = $this->validatedCurrency();
        $days = in_array($this->dateRange, ['7', '30', '90'], true) ? (int) $this->dateRange : 30;
        $to = now();
        $from = $to->copy()->subDays($days - 1)->startOfDay();
        $transactions = $this->deliveryTransactions($this->deliveryAccounts($company, $currency), $from, $to)
            ->with(['account.owner', 'createdBy'])->latest('created_at')->latest('id')->limit(5001)->get();
        if ($transactions->count() > 5000) {
            throw ValidationException::withMessages(['deliveryBusinessReference' => __('delivery_admin.closure.export_limit')]);
        }
        $references = DeliveryStatement::references($transactions, false);
        activity('delivery_finance')->causedBy(auth()->user())->withProperties([
            'company_id' => $company?->id, 'currency' => $currency, 'rows' => $transactions->count(),
            'owner_type' => $this->deliveryOwner, 'period_days' => $days, 'type' => $this->deliveryType, 'direction' => $this->deliveryDirection,
        ])->log('delivery_statement_exported');

        return response()->streamDownload(function () use ($transactions, $references): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                'posted_at', 'account', 'currency', 'transaction_type', 'direction', 'amount',
                'balance_before', 'balance_after', 'reference', 'actor', 'note',
            ], escape: '');
            foreach ($transactions as $transaction) {
                fputcsv($stream, [
                    $transaction->created_at?->format('Y-m-d H:i:s'),
                    DeliveryStatement::safeCsvText((string) ($transaction->account?->owner?->name ?? $transaction->account?->owner?->first_name ?? '')),
                    $transaction->account?->currency,
                    $transaction->transaction_type, $transaction->direction, $transaction->amount,
                    $transaction->balance_before, $transaction->balance_after,
                    DeliveryStatement::safeCsvText($references[$transaction->id]['label'] ?? ''),
                    DeliveryStatement::safeCsvText((string) ($transaction->createdBy?->name ?? '')),
                    DeliveryStatement::safeCsvText((string) ($transaction->note ?? '')),
                ], escape: '');
            }
            fclose($stream);
        }, 'delivery-statement-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function updatedDeliveryBusinessReference(): void { $this->deliveryPage = 1; }
    public function updatedDeliveryActor(): void { $this->deliveryPage = 1; }

    private function validatedCurrency(): ?string
    {
        if ($this->deliveryCurrency === '') {
            return null;
        }
        abort_unless(preg_match('/^[A-Z]{3}$/D', $this->deliveryCurrency) === 1, 422);
        return $this->deliveryCurrency;
    }

    private function validatedTransactionId(): int
    {
        abort_unless(ctype_digit($this->deliveryReference) && (int) $this->deliveryReference > 0, 422);
        return (int) $this->deliveryReference;
    }

    public function updatedCompanyFilter(): void
    {
        $this->deliveryPage = 1;
        $this->deliveryReconciliation = null;
        $this->deliveryReference = '';
    }

    public function updatedReconciliationIssue(): void
    {
        $this->deliveryReconciliation = null;
    }

    public function updatedDeliveryType(): void { $this->deliveryPage = 1; }
    public function updatedDeliveryDirection(): void { $this->deliveryPage = 1; }
    public function updatedDeliveryReference(): void { $this->deliveryPage = 1; }

    public function updatedDeliveryCurrency(): void
    {
        $this->deliveryPage = 1;
        $this->deliveryReconciliation = null;
    }

    public function updatedDeliveryOwner(): void
    {
        $this->deliveryPage = 1;
    }

    public function updatedDateRange(): void
    {
        $this->deliveryPage = 1;
    }

    private function deliveryTotals(\Illuminate\Database\Eloquent\Builder $accounts, $from, $to): array
    {
        $totals = [];
        // DB decimal SUM, grouped by account owner type and currency. Never mix units.
        foreach ((clone $accounts)->select('owner_type', 'currency')
            ->selectRaw('SUM(current_balance) AS balance, SUM(CASE WHEN is_suspended = 1 THEN 1 ELSE 0 END) AS restricted_accounts')
            ->groupBy('owner_type', 'currency')->orderBy('owner_type')->orderBy('currency')->get() as $row) {
            $key = $row->owner_type.':'.$row->currency;
            $totals[$key] = [
                'owner_type' => $row->owner_type,
                'currency' => $row->currency,
                'balance' => (string) $row->balance,
                'restricted_accounts' => (int) $row->restricted_accounts,
                'debits' => '0.00',
                'credits' => '0.00',
            ];
        }
        $accountIds = (clone $accounts)->select('id');
        foreach (DeliveryFinancialTransaction::query()
            ->join('delivery_financial_accounts as accounts', 'accounts.id', '=', 'delivery_financial_transactions.account_id')
            ->whereIn('account_id', $accountIds)
            ->whereBetween('delivery_financial_transactions.created_at', [$from, $to])
            ->select('accounts.owner_type', 'accounts.currency', 'delivery_financial_transactions.direction')
            ->selectRaw('SUM(delivery_financial_transactions.amount) AS total')
            ->groupBy('accounts.owner_type', 'accounts.currency', 'delivery_financial_transactions.direction')->get() as $row) {
            $key = $row->owner_type.':'.$row->currency;
            if (isset($totals[$key]) && in_array($row->direction, ['credit', 'debit'], true)) {
                $totals[$key][$row->direction === 'debit' ? 'debits' : 'credits'] = (string) $row->total;
            }
        }

        return array_values($totals);
    }

    private function customerPaymentCounts($from, $to): ?array
    {
        if (! Schema::hasTable('customer_payment_checkouts') || ! Schema::hasTable('customer_payment_refunds')) {
            return null;
        }
        $checkouts = DB::table('customer_payment_checkouts')->whereBetween('created_at', [$from, $to]);
        $refunds = DB::table('customer_payment_refunds')->whereBetween('created_at', [$from, $to]);

        return [
            'completed' => (clone $checkouts)->where('state', 'completed')->whereNotNull('receipt')->count(),
            'awaiting_payment' => (clone $checkouts)->where('state', 'awaiting_payment')->count(),
            'paid_pending_finalization' => (clone $checkouts)->where('state', 'paid_pending_finalization')->count(),
            'requires_reconciliation' => (clone $checkouts)->where('state', 'requires_reconciliation')->count(),
            'refund_pending' => (clone $refunds)->where('state', '!=', 'confirmed')->count(),
            'refund_confirmed' => (clone $refunds)->where('state', 'confirmed')->count(),
            'reconciliation' => $this->customerReconciliation(),
        ];
    }

    /** Lifetime reconciliation of acquired provider evidence, separate from payouts. */
    private function customerReconciliation(): ?array
    {
        if (! Schema::hasTable('customer_payment_provider_transactions')) {
            return null;
        }
        $evidence = DB::table('customer_payment_provider_transactions');
        $refunds = DB::table('customer_payment_refunds');
        $totals = [];
        // Exact decimal aggregation by account and currency; never mix USD/SYP
        // or infer merchant/worker settlement from matched customer money.
        foreach ((clone $evidence)->where('state', 'matched')
            ->select('provider_account', 'currency_id', 'tran_type_id')
            ->selectRaw('SUM(amount) AS total_amount')
            ->groupBy('provider_account', 'currency_id', 'tran_type_id')->get() as $row) {
            $key = $row->provider_account.':'.$row->currency_id;
            $totals[$key] ??= ['account' => mb_substr($row->provider_account, 0, 12),
                'currency' => (int) $row->currency_id === 1 ? 'USD' : 'SYP',
                'collected' => '0.00', 'refunded' => '0.00'];
            $totals[$key][(int) $row->tran_type_id === 1 ? 'collected' : 'refunded'] = (string) $row->total_amount;
        }

        return [
            'totals' => array_values($totals),
            'unmatched' => (clone $evidence)->whereIn('state', ['pending', 'unmatched'])->count(),
            'conflicts' => (clone $evidence)->where('state', 'conflict')->count(),
            'submitted' => (clone $refunds)->where('state', 'submitted')->count(),
            'refund_review' => (clone $refunds)->whereIn('state', ['unknown', 'review_required'])->count(),
            'last_observation' => (clone $evidence)->max('created_at'),
            'cases' => (clone $evidence)->where('state', '!=', 'matched')->latest('updated_at')->limit(20)
                ->get(['id', 'bill_no', 'tran_id', 'amount', 'currency_id', 'state', 'exception_code']),
            'refund_cases' => (clone $refunds)->whereIn('state', ['unknown', 'review_required', 'submitted'])
                ->latest('updated_at')->limit(20)->get(['id', 'checkout_id', 'amount', 'currency_id', 'state', 'exception_code']),
            'delivery_refund_review_count' => DB::table('customer_payment_checkouts')->where('exception_code', 'DELIVERY_CANCELLATION_REFUND_REVIEW')->count(),
            'delivery_refund_cases' => DB::table('customer_payment_checkouts')->where('exception_code', 'DELIVERY_CANCELLATION_REFUND_REVIEW')
                ->latest('updated_at')->limit(50)->get(['id', 'section', 'amount', 'currency_id', 'state', 'exception_code']),
        ];
    }
}
