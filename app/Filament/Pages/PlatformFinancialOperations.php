<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesPlatformAdminResource;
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
    use AuthorizesPlatformAdminResource;

    public string $dateRange = '30';

    public string $reviewReference = '';

    #[\Livewire\Attributes\Locked]
    public ?array $deliveryReconciliation = null;

    public function scanDeliveryReconciliation(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->deliveryReconciliation = app(\Modules\Delivery\Services\DeliveryReconciliationService::class)->scan();
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'ماليات المنصة';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.platform-financial-operations';

    public static function canReviewPaymentExceptions(): bool
    {
        return self::canAccess() && self::dashboardAllowed('platform_finance.update');
    }

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::general();
    }

    public static function canAccess(): bool
    {
        return self::dashboardAllowed('platform_finance.view');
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
        return 'العمليات المالية للمنصة';
    }

    public function getSubheading(): ?string
    {
        return 'عرض مالي موحد يعتمد على القيم المحفوظة في الـ backend فقط.';
    }

    public function getViewData(): array
    {
        $days = max(7, (int) $this->dateRange);
        $from = now()->subDays($days - 1)->startOfDay();
        $to = now();

        $restaurantCompleted = Order::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', OrderStatus::Completed->value);

        $supermarketCompleted = SmOrder::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', SmOrderStatus::Completed->value);

        $deliveryTransactions = DeliveryFinancialTransaction::query()
            ->whereBetween('created_at', [$from, $to]);

        $companyAccounts = DeliveryFinancialAccount::query()
            ->where('owner_type', DeliveryCompany::class);

        $restaurantFinancialSetting = RestaurantFinancialSetting::query()
            ->latest('id')
            ->first();

        $restaurantCommissionType = match ($restaurantFinancialSetting?->commission_type) {
            'percent' => 'نسبة مئوية',
            'fixed' => 'مبلغ ثابت',
            default => null,
        };

        return [
            'customerPayments' => $this->customerPaymentCounts($from, $to),
            'rangeOptions' => ['7' => '7 أيام', '30' => '30 يوم', '90' => '90 يوم'],
            'restaurant' => [
                'completed_orders' => (clone $restaurantCompleted)->count(),
                'customer_total' => (float) (clone $restaurantCompleted)->sum('total_amount'),
                'subtotal' => (float) (clone $restaurantCompleted)->sum('subtotal'),
                'discounts' => (float) (clone $restaurantCompleted)->sum('discount_amount'),
                'service_fees' => (float) (clone $restaurantCompleted)->sum('service_fee'),
                'commission' => (float) (clone $restaurantCompleted)->sum('commission_amount'),
                'merchant_net' => (float) (clone $restaurantCompleted)->sum('merchant_net_amount'),
                'platform_coupon_cost' => (float) (clone $restaurantCompleted)->sum('platform_coupon_cost'),
                'merchant_coupon_funding' => (float) (clone $restaurantCompleted)->sum('coupon_merchant_funded_amount'),
                'platform_net' => (float) (clone $restaurantCompleted)->sum('platform_net_revenue'),
                'unsnapshotted' => (clone $restaurantCompleted)->whereNull('financial_snapshot')->count(),
                'cancelled_orders' => Order::query()->whereBetween('created_at', [$from, $to])->where('status', OrderStatus::Cancelled->value)->count(),
                'commission_setting_type' => $restaurantCommissionType,
                'commission_setting_value' => $restaurantFinancialSetting !== null ? (float) $restaurantFinancialSetting->commission_value : null,
                'settlement_status' => $restaurantFinancialSetting !== null
                    ? 'الطلبات الجديدة تحفظ settlement snapshot عند الإنشاء، وتثبت تمويل Platform Coupon لحظة الاستخدام.'
                    : 'لا يوجد RestaurantFinancialSetting حالياً؛ الطلبات الجديدة تحفظ snapshot بعمولة صفر حتى يتم تعريف الإعداد.',
                'url' => OrderResource::getUrl('index'),
            ],
            'supermarket' => [
                'completed_orders' => (clone $supermarketCompleted)->count(),
                'customer_total' => (float) (clone $supermarketCompleted)->sum('total_amount'),
                'subtotal' => (float) (clone $supermarketCompleted)->sum('subtotal'),
                'discounts' => (float) (clone $supermarketCompleted)->sum('discount_amount'),
                'service_fees' => (float) (clone $supermarketCompleted)->sum('service_fee'),
                'commission' => (float) (clone $supermarketCompleted)->sum('commission_amount'),
                'store_net' => (float) (clone $supermarketCompleted)->sum('merchant_net_amount'),
                'platform_coupon_cost' => (float) (clone $supermarketCompleted)->sum('platform_coupon_cost'),
                'merchant_coupon_funding' => (float) (clone $supermarketCompleted)->sum('coupon_merchant_funded_amount'),
                'platform_net' => (float) (clone $supermarketCompleted)->sum('platform_net_revenue'),
                'unsnapshotted' => (clone $supermarketCompleted)->whereNull('financial_snapshot')->count(),
                'url' => SmOrderResource::getUrl('index'),
            ],
            'delivery' => [
                'debits' => (float) (clone $deliveryTransactions)->where('direction', 'debit')->sum('amount'),
                'credits' => (float) (clone $deliveryTransactions)->where('direction', 'credit')->sum('amount'),
                'company_balance' => (float) (clone $companyAccounts)->sum('current_balance'),
                'suspended_accounts' => (clone $companyAccounts)->where('is_suspended', true)->count(),
                'url' => DeliveryOrderResource::getUrl('index'),
            ],
            'recentTransactions' => DeliveryFinancialTransaction::query()
                ->with('account.owner')
                ->whereBetween('created_at', [$from, $to])
                ->latest('created_at')
                ->limit(20)
                ->get(),
        ];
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
