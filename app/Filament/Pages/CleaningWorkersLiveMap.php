<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\WorkerResource;
use App\Filament\Support\AdminNavigationGroup;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

final class CleaningWorkersLiveMap extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected string $view = 'filament.cleaning-admin.pages.cleaning-workers-live-map';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return AdminNavigationGroup::cleaning();
    }

    public static function getNavigationLabel(): string
    {
        return 'خريطة رصد العمال';
    }

    public static function canAccess(): bool
    {
        return WorkerResource::canViewAny() || CleaningWorkerResource::canViewAny();
    }

    public function getTitle(): string
    {
        return 'خريطة رصد العمال المباشرة';
    }

    /** @return array<string, mixed> */
    public function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);

        return [
            'liveMapConfig' => [
                'endpoint' => route('admin.cleaning-workers.live-locations'),
                'pollIntervalMs' => 15000,
                'defaultCenter' => [33.5138, 36.2765],
                'focusWorkerId' => request()->integer('worker') ?: null,
            ],
        ];
    }
}
