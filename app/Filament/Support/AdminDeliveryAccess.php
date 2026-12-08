<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use Filament\Facades\Filament;

final class AdminDeliveryAccess
{
    public static function allows(string $permission): bool
    {
        return auth()->id() !== null && self::allowsFor((int) auth()->id(), $permission);
    }

    public static function allowsFor(int $userId, string $permission): bool
    {
        // Re-read the actor rather than relying on a hydrated action's permissions.
        $user = User::query()->find($userId);

        return $user !== null && $user->is_active
            && $user->canAccessPanel(Filament::getPanel('admin'))
            && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
