<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\SystemAlertStatus;
use App\Filament\Resources\CleaningBanners\CleaningBannerResource;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Disputes\DisputeResource;
use App\Filament\Resources\EventBookings\EventBookingResource;
use App\Filament\Resources\SosAlerts\SosAlertResource;
use App\Filament\Resources\SupportCases\SupportCaseResource;
use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Filament\Resources\Workers\WorkerResource;
use App\Filament\Support\CleaningDashboardSummary;
use App\Models\SystemAlert;
use BackedEnum;
use Filament\Pages\Page;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\EventBooking;

final class CleaningOverview extends Page
{
    protected static string|BackedEnum|null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedHome;

    protected string $view = 'filament.cleaning-admin.pages.cleaning-overview';

    protected static ?int $navigationSort = 0;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::cleaning();
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_admin.overview.title');
    }

    public static function hasCleaningAccess(): bool
    {
        return CleaningBookingResource::canViewAny()
            || WorkerResource::canViewAny()
            || DisputeResource::canViewAny()
            || CleaningBannerResource::canViewAny();
    }

    public static function canAccess(): bool
    {
        return self::hasCleaningAccess() || SystemAlertResource::canViewAny();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::hasCleaningAccess();
    }

    public function getTitle(): string
    {
        return __('cleaning_admin.overview.title');
    }

    public function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);

        $links = [];
        foreach ([
            CleaningBookingResource::class,
            EventBookingResource::class,
            WorkerResource::canViewAny() ? WorkerResource::class : CleaningWorkerResource::class,
            DisputeResource::class,
            SupportCaseResource::class,
            SosAlertResource::class,
            CleaningBannerResource::class,
        ] as $resource) {
            if ($resource::canViewAny()) {
                $links[] = ['label' => $resource::getNavigationLabel(), 'url' => $resource::getUrl('index'), 'icon' => $resource::getNavigationIcon()];
            }
        }

        if (CleaningWorkersLiveMap::canAccess()) {
            $links[] = [
                'label' => CleaningWorkersLiveMap::getNavigationLabel(),
                'url' => CleaningWorkersLiveMap::getUrl(),
                'icon' => CleaningWorkersLiveMap::getNavigationIcon(),
            ];
        }

        $alerts = null;
        if (SystemAlertResource::canViewAny()) {
            $query = SystemAlert::query()
                ->whereIn('booking_type', ['cleaning_booking', CleaningBooking::class, 'event_booking', EventBooking::class, 'worker', \App\Models\Worker::class])
                ->whereIn('status', [SystemAlertStatus::New->value, SystemAlertStatus::Acknowledged->value]);
            $alerts = [
                'count' => (clone $query)->count(),
                'items' => $query->latest('created_at')->limit(3)->get()->map(fn (SystemAlert $alert): array => [
                    'label' => $alert->alert_type->label(),
                    'meta' => $alert->severity->label(),
                    'url' => SystemAlertResource::getUrl('view', ['record' => $alert]),
                    'tone' => 'warning',
                ])->all(),
                'url' => SystemAlertResource::getUrl('index', ['tab' => 'open', 'filters' => ['booking_type' => ['value' => 'cleaning']]]),
            ];
        }

        $inventory = [];
        $materials = \App\Filament\Resources\CleaningMaterials\CleaningMaterialResource::class;
        $equipment = \App\Filament\Resources\CleaningSpecialServiceEquipment\CleaningSpecialServiceEquipmentResource::class;
        if ($materials::canViewAny()) {
            $inventory[] = ['label' => 'مواد تحتاج إعادة تزويد',
                'icon' => 'heroicon-o-cube',
                'value' => \Modules\Cleaning\Models\CleaningMaterial::query()->where('is_active', true)->whereColumn('stock_quantity', '<=', 'low_stock_threshold')->count(),
                'url' => $materials::getUrl('index'), 'tone' => 'warning'];
        }
        if ($equipment::canViewAny()) {
            $inventory[] = ['label' => 'معدات تحتاج متابعة',
                'icon' => 'heroicon-o-wrench-screwdriver',
                'value' => \Modules\Cleaning\Models\CleaningSpecialServiceEquipment::query()->whereIn('status', ['maintenance', 'broken', 'lost'])->count(),
                'url' => $equipment::getUrl('index'), 'tone' => 'warning'];
        }
        if (CleaningInventoryOperations::canAccess()) {
            foreach (['stock_issue', 'awaiting_return'] as $status) {
                $inventory[] = ['label' => __('cleaning_inventory_operations.filters.'.$status),
                    'icon' => $status === 'stock_issue' ? 'heroicon-o-archive-box' : 'heroicon-o-arrow-uturn-left',
                    'value' => CleaningInventoryOperations::queryFor($status)->count(),
                    'url' => CleaningInventoryOperations::getUrl(['status' => $status]), 'tone' => 'warning'];
            }
        }
        return ['bookings' => CleaningDashboardSummary::bookings(), 'links' => $links, 'alerts' => $alerts, 'inventory' => $inventory];
    }
}
