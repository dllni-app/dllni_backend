<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\SystemAlertStatus;
use App\Enums\SupportCaseStatus;
use App\Enums\SupportCasePriority;
use App\Filament\Resources\SupportCases\SupportCaseResource;
use App\Models\SupportCase;
use App\Filament\Company\Support\OperationalOrders;
use App\Filament\Pages\CleaningOverview;
use App\Filament\Pages\DeliveryOperationsHub;
use App\Filament\Pages\RestaurantSectionHub;
use App\Filament\Pages\SupermarketSectionHub;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Filament\Resources\SmOrders\Tables\SmOrdersTable;
use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Filament\Support\CleaningDashboardSummary;
use App\Filament\Support\RestaurantOrderAttention;
use App\Models\SystemAlert;
use Filament\Widgets\Widget;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Enums\SmOrderStatus;
use Modules\Supermarket\Models\SmOrder;

final class PlatformOperationsOverviewWidget extends Widget
{
    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.platform-operations-overview';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        $sections = [];

        if (OrderResource::canViewAny()) {
            $attention = RestaurantOrderAttention::query(Order::query());
            $count = (clone $attention)->count();
            $url = OrderResource::getUrl('index', ['tab' => 'attention']);
            $sections[] = [
                'title' => 'المطاعم',
                'icon' => 'heroicon-o-building-storefront',
                'url' => RestaurantSectionHub::canAccess() ? RestaurantSectionHub::getUrl() : OrderResource::getUrl('index'),
                'metrics' => [
                    ['label' => 'طلبات نشطة', 'icon' => 'heroicon-o-clipboard-document-list', 'value' => RestaurantOrderAttention::active(Order::query())->count()],
                    ['label' => 'تحتاج متابعة', 'icon' => 'heroicon-o-eye', 'value' => $count, 'url' => $url, 'tone' => $count > 0 ? 'warning' : 'neutral'],
                ],
                'attentionCount' => $count,
                'attentionUrl' => $url,
                'items' => $attention->with(['restaurant', 'disputes', 'deliveryOrder'])
                    ->oldest('created_at')->orderBy('id')->limit(3)->get()
                    ->map(fn (Order $o): array => [
                        'label' => $o->order_number.' — '.($o->restaurant?->name ?? '—'),
                        'meta' => RestaurantOrderAttention::label($o) ?? 'تحتاج متابعة',
                        'url' => OrderResource::getUrl('view', ['record' => $o]),
                        'tone' => 'warning',
                    ])->all(),
            ];
        } elseif (RestaurantSectionHub::canAccess()) {
            $sections[] = $this->linkOnly('المطاعم', RestaurantSectionHub::getUrl(), 'heroicon-o-building-storefront');
        }

        if (SmOrderResource::canViewAny()) {
            $attention = SmOrdersTable::attentionQuery(SmOrder::query());
            $count = (clone $attention)->count();
            $url = SmOrderResource::getUrl('index', ['tab' => 'attention']);
            $sections[] = [
                'title' => 'السوبرماركت',
                'icon' => 'heroicon-o-shopping-cart',
                'url' => SupermarketSectionHub::canAccess() ? SupermarketSectionHub::getUrl() : SmOrderResource::getUrl('index'),
                'metrics' => [
                    ['label' => 'طلبات نشطة', 'icon' => 'heroicon-o-clipboard-document-list', 'value' => SmOrder::query()->whereNotIn('status', [SmOrderStatus::Completed->value, SmOrderStatus::Cancelled->value])->count()],
                    ['label' => 'تحتاج متابعة', 'icon' => 'heroicon-o-eye', 'value' => $count, 'url' => $url, 'tone' => $count > 0 ? 'warning' : 'neutral'],
                ],
                'attentionCount' => $count,
                'attentionUrl' => $url,
                'items' => $attention->with(['store', 'disputes', 'deliveryOrder'])
                    ->oldest('created_at')->orderBy('id')->limit(3)->get()
                    ->map(fn (SmOrder $o): array => [
                        'label' => $o->order_number.' — '.($o->store?->name ?? '—'),
                        'meta' => SmOrdersTable::attentionLabel($o),
                        'url' => SmOrderResource::getUrl('view', ['record' => $o]),
                        'tone' => 'warning',
                    ])->all(),
            ];
        } elseif (SupermarketSectionHub::canAccess()) {
            $sections[] = $this->linkOnly('السوبرماركت', SupermarketSectionHub::getUrl(), 'heroicon-o-shopping-cart');
        }

        if (CleaningOverview::hasCleaningAccess()) {
            $summary = CleaningDashboardSummary::bookings();
            $sections[] = $summary === null
                ? $this->linkOnly('التنظيف', CleaningOverview::getUrl(), 'heroicon-o-sparkles')
                : ['title' => 'التنظيف', 'url' => CleaningOverview::getUrl(), 'icon' => 'heroicon-o-sparkles', ...$summary,
                    'metrics' => array_slice($summary['metrics'], 0, 2)];
        }

        if (DeliveryOrderResource::canViewAny()) {
            $attention = OperationalOrders::query(DeliveryOrder::query(), 'attention');
            $count = (clone $attention)->count();
            $url = DeliveryOrderResource::getUrl('index', ['tab' => 'attention']);
            $sections[] = [
                'title' => 'التوصيل',
                'icon' => 'heroicon-o-truck',
                'url' => DeliveryOperationsHub::canAccess() ? DeliveryOperationsHub::getUrl() : DeliveryOrderResource::getUrl('index'),
                'metrics' => [
                    ['label' => 'طلبات توصيل نشطة', 'icon' => 'heroicon-o-truck', 'value' => OperationalOrders::query(DeliveryOrder::query(), 'active')->count()],
                    ['label' => 'تحتاج متابعة', 'icon' => 'heroicon-o-eye', 'value' => $count, 'url' => $url, 'tone' => $count > 0 ? 'warning' : 'neutral'],
                ],
                'attentionCount' => $count,
                'attentionUrl' => $url,
                'items' => OperationalOrders::withAttentionReason($attention, null)
                    ->with('company:id,name')->orderBy('attention_priority')->orderBy('updated_at')->orderBy('id')->limit(3)->get()
                    ->map(fn (DeliveryOrder $o): array => [
                        'label' => $o->order_number.' — '.($o->company?->name ?? '—'),
                        'meta' => OperationalOrders::reason($o) ?? '—',
                        'url' => DeliveryOrderResource::getUrl('view', ['record' => $o]),
                        'tone' => 'warning',
                    ])->all(),
            ];
        }

        $alerts = SystemAlertResource::canViewAny() ? [
            'count' => SystemAlert::query()->whereIn('status', [
                SystemAlertStatus::New->value, SystemAlertStatus::Acknowledged->value,
            ])->count(),
            'url' => SystemAlertResource::getUrl('index', ['tab' => 'open']),
        ] : null;

        $urgentSupport = SupportCaseResource::canViewAny() ? [
            'count' => SupportCase::query()->where('priority', SupportCasePriority::Critical->value)
                ->whereIn('status', SupportCaseStatus::activeValues())->count(),
            'url' => SupportCaseResource::getUrl('index', ['tab' => 'urgent']),
        ] : null;

        return ['sections' => $sections, 'alerts' => $alerts, 'urgentSupport' => $urgentSupport];
    }

    private function linkOnly(string $title, string $url, string $icon): array
    {
        return ['title' => $title, 'url' => $url, 'icon' => $icon, 'metrics' => [], 'attentionCount' => null, 'attentionUrl' => null, 'items' => []];
    }
}
