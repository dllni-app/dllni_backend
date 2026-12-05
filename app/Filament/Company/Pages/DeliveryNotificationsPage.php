<?php

declare(strict_types=1);

namespace App\Filament\Company\Pages;

use App\Enums\PermissionGroup;
use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\WithPagination;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Services\DeliveryCompanyContextService;
use Modules\Delivery\Services\DeliveryNotificationService;

final class DeliveryNotificationsPage extends Page
{
    use WithPagination;

    public string $filter = 'all';

    public int $unreadCount = 0;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.company.pages.delivery-notifications';

    public static function getNavigationGroup(): ?string
    {
        return __('delivery_company.nav_groups.notifications');
    }

    public static function getNavigationLabel(): string
    {
        return __('delivery_company.notifications.nav_label');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can(PermissionGroup::DeliveryOrders->value.'.view') ?? false;
    }

    public function mount(): void
    {
        $this->loadNotifications();
    }

    public function updatedFilter(): void
    {
        $this->filter = $this->filter === 'unread' ? 'unread' : 'all';
        $this->resetPage();
        $this->loadNotifications();
    }

    public function hydrate(): void
    {
        $this->loadNotifications();
    }

    public function markAsRead(string $notificationId): void
    {
        app(DeliveryNotificationService::class)->markAsRead(auth()->user(), $notificationId, $this->company());
        $this->loadNotifications();
    }

    public function markAllAsRead(): void
    {
        app(DeliveryNotificationService::class)->markAllAsRead(auth()->user(), $this->company());
        $this->resetPage();
        $this->loadNotifications();
    }

    public function orderUrl(?int $orderId): ?string
    {
        if ($orderId === null) {
            return null;
        }

        $record = DeliveryOrderResource::getEloquentQuery()->find($orderId);
        return $record && DeliveryOrderResource::canView($record) ? DeliveryOrderResource::getUrl('view', ['record' => $record], panel: 'company') : null;
    }

    public function getTitle(): string|Htmlable
    {
        return __('delivery_company.notifications.title');
    }

    private function loadNotifications(): void
    {
        $this->unreadCount = app(DeliveryNotificationService::class)->unreadCountForUser(auth()->user(), $this->company());
    }

    public function notifications(): LengthAwarePaginator
    {
        return app(DeliveryNotificationService::class)->paginateForCompany(auth()->user(), $this->company(), $this->filter === 'unread');
    }

    private function company(): DeliveryCompany
    {
        abort_unless(self::canAccess(), 403);
        return app(DeliveryCompanyContextService::class)->resolveFromUser(auth()->user());
    }
}
