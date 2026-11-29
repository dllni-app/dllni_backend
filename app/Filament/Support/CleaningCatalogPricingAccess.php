<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

final class CleaningCatalogPricingAccess
{
    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return CleaningHomeTypeResource::canViewAny() && $user !== null
            && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }

    public static function canViewAny(): bool
    {
        return self::allowed('cleaning-v3-catalog.view');
    }

    public static function canCreate(): bool
    {
        return self::canViewAny() && self::allowed('cleaning-v3-catalog.create');
    }

    public static function canEdit(CleaningV3CatalogVersion $record): bool
    {
        return self::canViewAny() && $record->status === CleaningV3CatalogVersion::DRAFT
            && self::allowed('cleaning-v3-catalog.update');
    }
}
