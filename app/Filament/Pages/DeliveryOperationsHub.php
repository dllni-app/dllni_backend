<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\DisputeStatus;
use App\Filament\Company\Support\OperationalOrders;
use App\Filament\Support\AdminDeliveryAccess;
use App\Filament\Support\DeliveryCompanyFilter;
use Modules\Delivery\Support\DeliveryWorkEligibility;
use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Support\AdminDeliveryLabels;
use App\Models\Dispute;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;

final class DeliveryOperationsHub extends Page
{
    use AuthorizesPlatformAdminResource;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?string $navigationLabel = 'مركز عمليات التوصيل';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.delivery-operations-hub';

    public string $companyFilter = '';

    public string $companySearch = '';

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::delivery();
    }

    public static function canAccess(): bool
    {
        return AdminDeliveryAccess::allows('platform_delivery_operations.view');
    }

    public function getTitle(): string
    {
        return 'مركز عمليات التوصيل';
    }

    public function getSubheading(): ?string
    {
        return 'متابعة الحالات التي تحتاج تدخل الإدارة عبر جميع شركات ومندوبي التوصيل.';
    }

    public function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);

        $company = DeliveryCompanyFilter::resolve($this->companyFilter);
        $companyFilters = $company ? ['company_id' => ['value' => (string) $company->id]] : [];
        $orders = DeliveryOrder::query()->when($company, fn ($query) => $query->where('company_id', $company->id));
        $drivers = DeliveryDriver::query()->when($company, fn ($query) => $query->where('company_id', $company->id));
        $orderUrl = fn (string $bucket): ?string => DeliveryOrderResource::canViewAny() ? DeliveryOrderResource::getUrl('index', [
            'filters' => ['operation' => ['value' => $bucket], ...$companyFilters],
        ]) : null;
        $metrics = [
            ['label' => 'تحتاج انتباه', 'icon' => 'heroicon-o-eye', 'value' => OperationalOrders::query(clone $orders, 'attention')->count(), 'tone' => 'danger', 'url' => $orderUrl('attention')],
            ['label' => 'طلبات نشطة', 'icon' => 'heroicon-o-truck', 'value' => OperationalOrders::query(clone $orders, 'active')->count(), 'tone' => 'primary', 'url' => $orderUrl('active')],
            ['label' => 'مندوبون متاحون', 'icon' => 'heroicon-o-users', 'value' => DeliveryWorkEligibility::availableAcrossCompanies($drivers)->count(), 'tone' => 'success',
                'url' => DeliveryDriverResource::canViewAny() ? DeliveryDriverResource::getUrl('index', ['filters' => ['effective_available' => ['value' => '1'], ...$companyFilters]]) : null],
        ];

        $queues = [];
        if (DeliveryOrderResource::canViewAny()) {
            $query = OperationalOrders::query(clone $orders, 'attention');
            $queues[] = [
                'title' => 'الطلبات التي تحتاج انتباه',
                'icon' => 'heroicon-o-eye',
                'count' => (clone $query)->count(),
                'items' => OperationalOrders::withAttentionReason($query, $company?->id)->with('company:id,name')->orderBy('attention_priority')->orderBy('updated_at')->orderBy('id')->limit(8)->get()
                    ->map(fn (DeliveryOrder $order): array => [
                        'label' => $order->order_number.' — '.($order->company?->name ?? '—'),
                        'meta' => OperationalOrders::reason($order).' · '.$order->updated_at?->diffForHumans(),
                        'url' => DeliveryOrderResource::getUrl('view', ['record' => $order]),
                        'tone' => (int) $order->attention_priority <= 3 ? 'danger' : 'warning',
                    ])->all(),
                'url' => $orderUrl('attention'),
                'emptyMessage' => 'لا توجد حالات حالياً.',
            ];
        }

        $followUps = [];
        if (DeliveryCompanyResource::canViewAny()) {
            $restricted = \Modules\Delivery\Models\DeliveryCompany::query()
                ->when($company, fn ($query) => $query->whereKey($company->id))
                ->whereNotIn('id', DeliveryWorkEligibility::companyAcceptsWorkQuery(\Modules\Delivery\Models\DeliveryCompany::query())->select('id'));
            $followUps[] = [
                'title' => 'شركات غير مؤهلة لاستقبال عمل جديد',
                'icon' => 'heroicon-o-building-office-2',
                'count' => (clone $restricted)->count(),
                'url' => DeliveryCompanyResource::getUrl('index', ['filters' => ['eligible' => ['value' => '0'], ...$companyFilters]]),
            ];
        }

        if (DeliveryDisputeResource::canViewAny()) {
            $disputes = Dispute::query()->where('booking_type', 'delivery_order')
                ->whereIn('status', [DisputeStatus::Open->value, DisputeStatus::UnderReview->value])
                ->when($company, fn ($query) => $query->whereHas('booking', fn ($order) => $order->where('company_id', $company->id)));
            $followUps[] = [
                'title' => 'نزاعات توصيل مفتوحة',
                'icon' => 'heroicon-o-chat-bubble-left-right',
                'count' => (clone $disputes)->count(),
                'url' => DeliveryDisputeResource::getUrl('index', ['filters' => ['open_cases' => ['value' => '1'], ...($company ? ['company_id' => ['company_id' => (string) $company->id]] : [])]]),
            ];
        }

        return [
            'companyOptions' => DeliveryCompanyFilter::options($this->companySearch, $company),
            'overviewKpis' => $metrics,
            'attentionQueues' => $queues,
            'followUps' => $followUps,
            'asOf' => now()->format('Y-m-d H:i:s'),
            'workflowLinks' => array_values(array_filter([
                \App\Filament\Pages\PlatformFinancialOperations::canAccess() ? ['label' => 'ماليات التوصيل', 'icon' => 'heroicon-o-banknotes', 'url' => \App\Filament\Pages\PlatformFinancialOperations::getUrl(['focus' => 'delivery', ...($company ? ['company' => (string) $company->id, 'owner' => 'company'] : [])]), 'tone' => 'neutral'] : null,
                \App\Filament\Resources\SystemAlerts\SystemAlertResource::canViewAny() ? ['label' => 'تنبيهات النظام', 'icon' => 'heroicon-o-bell', 'url' => \App\Filament\Resources\SystemAlerts\SystemAlertResource::getUrl('index', ['filters' => ['booking_type' => ['value' => 'delivery_order']]]), 'tone' => 'neutral'] : null,
            ])),
        ];
    }
}
