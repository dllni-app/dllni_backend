<?php

declare(strict_types=1);

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Facades\Filament;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Support\Icons\Heroicon;

final class CleaningOperationsCluster extends Cluster
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'عمليات التنظيف';

    // Filament does not derive the breadcrumb from the navigation label.
    // Keep Arabic consistently in the cleaning booking workflow.
    protected static ?string $clusterBreadcrumb = 'عمليات التنظيف';

    protected static ?int $navigationSort = 1;

    // Keep the established route prefix and old links, but expose the
    // authorized resources directly in the cleaning navigation group.
    protected static bool $shouldRegisterSubNavigation = false;

    protected static bool $shouldRegisterNavigation = false;

    public static function registerNavigationItems(): void
    {
        foreach (static::getClusteredComponents() as $component) {
            if (! $component::shouldRegisterNavigation() || ! $component::canAccess()) {
                continue;
            }
            foreach ($component::getNavigationItems() as $item) {
                Filament::getCurrentOrDefaultPanel()->navigationItems([
                    $item->group(static::getNavigationGroup()),
                ]);
            }
        }
    }

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::cleaning();
    }
}
