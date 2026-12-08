<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\RestaurantAdminReadinessFilter;
use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use App\Filament\Resources\RestaurantProducts\RestaurantProductResource;
use App\Filament\Resources\Restaurants\RestaurantResource;
use App\Filament\Support\RestaurantAdminUrls;
use App\Filament\Support\RestaurantOrderAttention;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Modules\Resturants\Enums\RestaurantDisputeStatus;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Models\RestaurantDocument;
use Modules\Resturants\Models\RestaurantOrderDispute;

final class RestaurantSectionHub extends Page
{
    use AuthorizesPlatformAdminResource;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?string $navigationLabel = null;

    protected static ?string $title = null;

    protected static ?int $navigationSort = 1;

    protected static bool $shouldRegisterNavigation = true;

    protected string $view = 'filament.cleaning-admin.pages.restaurant-section-hub';

    public static function canAccess(): bool
    {
        return self::dashboardAllowed('restaurant_orders.view')
            || self::dashboardAllowed('restaurants.view')
            || self::dashboardAllowed('restaurant_disputes.view')
            || self::dashboardAllowed('restaurant_catalog.view');
    }

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::restaurants();
    }

    public static function getNavigationLabel(): string
    {
        return __('restaurant_admin.hub.nav_title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('restaurant_admin.hub.page_title');
    }

    public function getViewData(): array
    {
        $now = now();

        $canRestaurants = RestaurantResource::canViewAny();
        $canOrders = OrderResource::canViewAny();
        $canDisputes = RestaurantOrderDisputeResource::canViewAny();

        $kpis = array_values(array_filter([
            $canRestaurants ? [
                'label' => __('restaurant_admin.hub.kpis.active_restaurants'),
                'icon' => 'heroicon-o-building-storefront',
                'value' => Restaurant::query()->where('is_active', true)->where(fn ($q) => $q->whereNull('suspension_until')->orWhere('suspension_until', '<=', $now))->count(),
                'url' => RestaurantResource::getUrl('index', ['tab' => 'enabled']),
                'tone' => 'success',
                'scope' => 'restaurants',
            ] : null,
            $canDisputes ? [
                'label' => __('restaurant_admin.hub.kpis.open_disputes'),
                'icon' => 'heroicon-o-chat-bubble-left-right',
                'value' => RestaurantOrderDispute::query()->whereIn('status', [
                    RestaurantDisputeStatus::Open->value,
                    RestaurantDisputeStatus::UnderReview->value,
                ])->count(),
                'url' => RestaurantAdminUrls::disputesOpenOrReview(),
                'tone' => 'danger',
                'scope' => 'disputes',
            ] : null,
            $canOrders ? [
                'label' => __('restaurant_admin.hub.kpis.active_orders'),
                'icon' => 'heroicon-o-clipboard-document-list',
                'value' => RestaurantOrderAttention::active(Order::query())->count(),
                'url' => OrderResource::getUrl('index', ['tab' => 'active']),
                'tone' => 'primary',
                'scope' => 'orders',
            ] : null,
            $canOrders ? [
                'label' => __('restaurant_admin.hub.kpis.attention_orders'),
                'icon' => 'heroicon-o-eye',
                'value' => RestaurantOrderAttention::query(Order::query())->count(),
                'url' => OrderResource::getUrl('index', ['tab' => 'attention']),
                'tone' => 'warning',
                'scope' => 'orders',
            ] : null,
        ]));

        $priorityRestaurants = $canRestaurants ? Restaurant::query()
            ->select(['id', 'name', 'reputation_score', 'warning_count', 'is_temporarily_closed', 'suspension_until'])
            ->where('suspension_until', '>', $now)
            ->orderByDesc('warning_count')
            ->orderBy('reputation_score')
            ->limit(6)
            ->get() : collect();

        $openDisputes = $canDisputes ? RestaurantOrderDispute::query()
            ->with(['order.restaurant:id,name'])
            ->whereIn('status', [
                RestaurantDisputeStatus::Open->value,
                RestaurantDisputeStatus::UnderReview->value,
            ])
            ->oldest('created_at')
            ->limit(6)
            ->get() : collect();

        $checklist = $canRestaurants ? [
            [
                'label' => __('restaurant_admin.hub.checklist.missing_operating_hours'),
                'icon' => 'heroicon-o-clock',
                'value' => Restaurant::query()->adminMissingOperatingHours()->count(),
                'url' => RestaurantAdminUrls::restaurantsIndex(RestaurantAdminReadinessFilter::MissingOperatingHours),
                'tone' => 'warning',
            ],
            [
                'label' => __('restaurant_admin.hub.checklist.missing_cuisine_types'),
                'icon' => 'heroicon-o-tag',
                'value' => Restaurant::query()->adminMissingCuisineTypes()->count(),
                'url' => RestaurantAdminUrls::restaurantsIndex(RestaurantAdminReadinessFilter::MissingCuisineTypes),
                'tone' => 'warning',
            ],
            [
                'label' => __('restaurant_admin.hub.checklist.missing_active_products'),
                'icon' => 'heroicon-o-cube',
                'value' => Restaurant::query()->adminMissingAvailableProducts()->count(),
                'url' => RestaurantAdminUrls::restaurantsIndex(RestaurantAdminReadinessFilter::MissingAvailableProducts),
                'tone' => 'danger',
            ],
            [
                'label' => 'وثائق منتهية أو تنتهي خلال 30 يوم',
                'icon' => 'heroicon-o-document-text',
                'value' => RestaurantDocument::query()
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now->copy()->addDays(30))
                    ->count(),
                'url' => RestaurantResource::getUrl('index', ['filters' => ['expiring_documents' => ['isActive' => true]]]),
                'tone' => 'warning',
            ],
        ] : [];

        $priorityRestaurantRows = $priorityRestaurants->map(fn (Restaurant $restaurant): array => [
            'label' => $restaurant->name,
            'meta' => __('restaurant_admin.hub.reputation_score').': '.(int) ($restaurant->reputation_score ?? 0)
                .' — '.__('restaurant_admin.hub.warning_count').': '.(int) ($restaurant->warning_count ?? 0),
            'url' => RestaurantResource::getUrl('view', ['record' => $restaurant]),
            'tone' => ($restaurant->warning_count ?? 0) > 0 ? 'warning' : 'neutral',
            'badge' => 'موقوف إدارياً',
        ])->all();

        $priorityDisputeRows = $openDisputes->map(fn (RestaurantOrderDispute $dispute): array => [
            'label' => $dispute->ticket_number,
            'meta' => ($dispute->order?->restaurant?->name ?? '—')
                .' — '.__('restaurant_admin.hub.status').': '.$this->translatedDisputeStatus($dispute),
            'url' => RestaurantOrderDisputeResource::getUrl('view', ['record' => $dispute]),
            'tone' => 'danger',
            'badge' => __('restaurant_admin.filters.requires_action'),
        ])->all();

        return [
            'kpis' => $kpis,
            'canRestaurants' => $canRestaurants,
            'canDisputes' => $canDisputes,
            'canOrders' => $canOrders,
            'priorityOrderRows' => $canOrders ? RestaurantOrderAttention::query(Order::query())->with(['restaurant', 'disputes', 'deliveryOrder'])->oldest('created_at')->limit(6)->get()->map(fn (Order $order): array => [
                'label' => $order->order_number,
                'meta' => $order->restaurant?->name ?? '—',
                'badge' => RestaurantOrderAttention::label($order),
                'tone' => 'warning',
                'url' => OrderResource::getUrl('view', ['record' => $order]),
            ])->all() : [],
            'catalogUrl' => ! ($canRestaurants || $canOrders || $canDisputes) && RestaurantProductResource::canViewAny() ? RestaurantProductResource::getUrl('index') : null,
            'priorityRestaurantRows' => $priorityRestaurantRows,
            'priorityDisputeRows' => $priorityDisputeRows,
            'checklist' => $checklist,
        ];
    }

    private function translatedDisputeStatus(RestaurantOrderDispute $dispute): string
    {
        $status = $dispute->status;
        $value = $status instanceof RestaurantDisputeStatus
            ? $status->value
            : (is_string($status) ? $status : RestaurantDisputeStatus::Open->value);

        return __('restaurant_admin.enums.dispute_status.'.$value);
    }
}
