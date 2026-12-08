<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningEquipmentReservations\CleaningEquipmentReservationResource;
use App\Filament\Resources\CleaningMaterialKits\CleaningMaterialKitResource;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;
use Modules\Cleaning\Models\CleaningEquipmentReservation;

final class CleaningInventoryOperations extends Page
{
    protected static ?string $cluster = CleaningMaterialsCluster::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;
    protected static ?int $navigationSort = 20;
    protected string $view = 'filament.cleaning-admin.pages.inventory-operations';

    public static function getNavigationLabel(): string
    {
        return 'التجهيز والعهد';
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        return CleaningMaterialKitResource::canViewAny() || CleaningEquipmentReservationResource::canViewAny();
    }

    public function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $queues = [];
        if (CleaningMaterialKitResource::canViewAny()) {
            foreach (['preparing' => 'مواد بانتظار التجهيز', 'ready' => 'مواد جاهزة للاستلام'] as $status => $label) {
                $queues[] = [
                    'label' => $label,
                    'value' => CleaningBookingMaterialKit::query()->where('status', $status)->count(),
                    'url' => CleaningMaterialKitResource::getUrl('index', ['filters' => ['status' => ['value' => $status]]]),
                ];
            }
        }
        if (CleaningEquipmentReservationResource::canViewAny()) {
            $reservations = CleaningEquipmentReservation::query()->whereNull('payment_quote_id');
            $queues[] = ['label' => 'معدات بانتظار التسليم',
                'value' => (clone $reservations)->where('status', 'reserved')->count(),
                'url' => CleaningEquipmentReservationResource::getUrl('index', ['filters' => ['status' => ['value' => 'reserved']]])];
            $queues[] = ['label' => 'معدات بانتظار اعتماد الإرجاع',
                'value' => (clone $reservations)->whereIn('status', ['return_pending_confirmation', 'failure_pending_confirmation'])->count(),
                'url' => CleaningEquipmentReservationResource::getUrl('index', ['filters' => ['return_review' => ['value' => 'pending']]])];
        }
        return ['queues' => $queues, 'canViewKits' => CleaningMaterialKitResource::canViewAny(),
            'canViewReservations' => CleaningEquipmentReservationResource::canViewAny()];
    }
}
