<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Models\User;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryCompanyStaff;

final class DeliveryCompanyContextService
{
    public function resolveFromUser(User $user): DeliveryCompany
    {
        abort_unless($user->is_active, 403);
        $ownedCompany = DeliveryCompany::query()
            ->where('owner_user_id', $user->id)
            ->first();

        if ($ownedCompany instanceof DeliveryCompany && $user->hasRole('delivery_company_admin')) {
            return $ownedCompany;
        }

        abort_unless($user->hasRole('delivery_company_staff'), 403);
        $staffMembership = DeliveryCompanyStaff::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->with('company')
            ->first();

        abort_unless($staffMembership?->company instanceof DeliveryCompany, 403);
        return $staffMembership->company;
    }

    public function companyIdForUser(User $user): int
    {
        return $this->resolveFromUser($user)->id;
    }
}
