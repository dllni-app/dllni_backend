<?php

declare(strict_types=1);

namespace App\Services\Fines;

use App\Models\User;

final class CustomerFineAccess
{
    public static function allows(string $permission): bool
    {
        $user = auth()->user();
        return $user instanceof User && $user->is_active
            && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can('customer-fines.'.$permission));
    }

    public static function authorize(string $permission): void
    {
        abort_unless(self::allows($permission), 403);
    }
}
