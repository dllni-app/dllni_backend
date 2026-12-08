<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Concerns\ResolvesSupermarketNavigationGroup;
use App\Filament\Resources\MasterProducts\MasterProductResource;
use App\Filament\Resources\SmOrderDisputes\SmOrderDisputeResource;
use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Filament\Resources\SmOrders\Tables\SmOrdersTable;
use App\Filament\Resources\SmStoreDocuments\SmStoreDocumentResource;
use App\Filament\Resources\SmStores\SmStoreResource;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Modules\Supermarket\Enums\SmDisputeStatus;

use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmOrderDispute;
use Modules\Supermarket\Models\SmStore;
use Modules\Supermarket\Models\SmStoreDocument;

final class SupermarketSectionHub extends Page
{
    use AuthorizesPlatformAdminResource;
    use ResolvesSupermarketNavigationGroup;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = null;

    protected static ?string $title = null;

    protected static ?int $navigationSort = 1;

    protected static bool $shouldRegisterNavigation = true;

    protected string $view = 'filament.supermarket-admin.pages.supermarket-section-hub';

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::supermarkets();
    }

    public static function canAccess(): bool
    {
        return self::dashboardAllowed('supermarket_orders.view')
            || self::dashboardAllowed('supermarket_stores.view')
            || self::dashboardAllowed('supermarket_disputes.view')
            || self::dashboardAllowed('supermarket_catalog.view');
    }

    public static function getNavigationLabel(): string
    {
        return __('supermarket_admin.hub.title');
    }

    public function getTitle(): string
    {
        return __('supermarket_admin.hub.title');
    }

    public function getViewData(): array
    {
        $now = CarbonImmutable::now();
        $canStores = SmStoreResource::canViewAny();
        $canOrders = SmOrderResource::canViewAny();
        $canDisputes = SmOrderDisputeResource::canViewAny();

        $metrics = [];
        $compliance = [];
        $fulfillment = [];

        if ($canStores) {
            $metrics[] = [
                'label' => __('supermarket_admin.metrics.total_stores'),
                'icon' => 'heroicon-o-building-storefront',
                'value' => SmStore::query()->where('is_active', true)->where(fn (Builder $query) => $query->whereNull('suspension_until')->orWhere('suspension_until', '<=', $now))->count(),
                'tone' => 'neutral',
            ];

            if (SmStoreDocumentResource::canViewAny()) {
                $pending = SmStoreDocument::query()->where('verification_status', 'pending')
                    ->with('store:id,name')->oldest('created_at');
                $compliance[] = $this->queue(
                    __('supermarket_admin.queues.pending_documents'),
                    'heroicon-o-document-text',
                    $pending,
                    fn (SmStoreDocument $document): array => $this->documentItem($document, $document->created_at?->diffForHumans() ?? '—'),
                    SmStoreDocumentResource::getUrl('index', ['filters' => ['verification_status' => ['value' => 'pending']]]),
                );

                $expiring = SmStoreDocument::query()->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now->addDays(30))
                    ->with('store:id,name')->orderBy('expires_at');
                $compliance[] = $this->queue(
                    __('supermarket_admin.queues.expiring_documents'),
                    'heroicon-o-calendar-days',
                    $expiring,
                    fn (SmStoreDocument $document): array => $this->documentItem($document, $document->expires_at?->format('Y-m-d') ?? '—'),
                    SmStoreDocumentResource::getUrl('index', ['filters' => ['expiring_documents' => ['isActive' => true]]]),
                );
            }

            $suspended = SmStore::query()->where('suspension_until', '>', $now)->orderBy('suspension_until');
            $compliance[] = $this->queue(
                __('supermarket_admin.queues.suspended_stores'),
                'heroicon-o-building-storefront',
                $suspended,
                fn (SmStore $store): array => [
                    'label' => $store->name,
                    'meta' => __('supermarket_admin.queues.suspended_until', ['date' => $store->suspension_until?->format('Y-m-d H:i') ?? '—']),
                    'url' => SmStoreResource::getUrl('view', ['record' => $store]),
                    'tone' => 'warning',
                ],
                SmStoreResource::getUrl('index', ['filters' => ['suspended' => ['isActive' => true]]]),
            );

        }

        if ($canOrders) {
            $metrics[] = [
                'label' => __('supermarket_admin.metrics.total_orders'),
                'icon' => 'heroicon-o-shopping-cart',
                'value' => SmOrder::query()->whereDate('created_at', $now->toDateString())->count(),
                'tone' => 'neutral',
                'url' => SmOrderResource::getUrl('index', ['filters' => ['created_today' => ['isActive' => true]]]),
            ];

            $attention = SmOrdersTable::attentionQuery(SmOrder::query())
                ->with(['store:id,name', 'disputes', 'deliveryOrder'])->oldest('created_at')->orderBy('id');
            $attentionQueue = $this->queue(
                __('supermarket_admin.tabs.attention'),
                'heroicon-o-eye',
                $attention,
                fn (SmOrder $order): array => [
                    'label' => $order->order_number.' - '.($order->store?->name ?? __('supermarket_admin.labels.unknown_store')),
                    'meta' => SmOrdersTable::attentionLabel($order),
                    'url' => SmOrderResource::getUrl('view', ['record' => $order]),
                    'tone' => 'warning',
                ],
                SmOrderResource::getUrl('index', ['tab' => 'attention']),
            );
            $fulfillment[] = $attentionQueue;
            $metrics[] = [
                'label' => __('supermarket_admin.tabs.attention'),
                'icon' => 'heroicon-o-eye',
                'value' => $attentionQueue['count'],
                'tone' => $attentionQueue['count'] > 0 ? 'warning' : 'neutral',
                'url' => $attentionQueue['url'],
            ];
        }

        if ($canDisputes) {
            $open = SmOrderDispute::query()
                ->whereIn('status', [SmDisputeStatus::Open->value, SmDisputeStatus::UnderReview->value])
                ->with(['order:id,order_number,store_id', 'order.store:id,name'])->oldest('created_at');
            $compliance[] = $this->queue(
                __('supermarket_admin.queues.open_disputes'),
                'heroicon-o-chat-bubble-left-right',
                $open,
                fn (SmOrderDispute $dispute): array => [
                    'label' => $dispute->ticket_number.' - '.($dispute->order?->order_number ?? '—'),
                    'meta' => $dispute->order?->store?->name ?? __('supermarket_admin.labels.unknown_store'),
                    'url' => SmOrderDisputeResource::getUrl('view', ['record' => $dispute]),
                    'tone' => 'danger',
                ],
                SmOrderDisputeResource::getUrl('index', ['filters' => ['requires_action' => ['isActive' => true]]]),
            );
        }

        return [
            'catalogUrl' => ! $canStores && ! $canOrders && ! $canDisputes && MasterProductResource::canViewAny() ? MasterProductResource::getUrl('index') : null,
            'overviewKpis' => $metrics,
            'attentionGroups' => array_values(array_filter([
                ['key' => 'compliance', 'queues' => $compliance],
                ['key' => 'fulfillment', 'queues' => $fulfillment],
            ], fn (array $group): bool => $group['queues'] !== [])),
        ];
    }

    private function documentItem(SmStoreDocument $document, string $meta): array
    {
        $type = $document->document_type?->value;

        return [
            'label' => ($document->store?->name ?? __('supermarket_admin.labels.unknown_store')).' - '.($type ? __('supermarket_admin.enums.document_type.'.$type) : '—'),
            'meta' => $meta,
            'url' => SmStoreDocumentResource::getUrl('view', ['record' => $document]),
            'tone' => 'warning',
        ];
    }

    private function queue(string $title, string $icon, Builder $query, callable $map, string $url): array
    {
        return [
            'title' => $title,
            'icon' => $icon,
            'count' => (clone $query)->reorder()->count(),
            'items' => $query->limit(3)->get()->map($map)->all(),
            'emptyMessage' => __('supermarket_admin.queues.empty'),
            'url' => $url,
        ];
    }
}
