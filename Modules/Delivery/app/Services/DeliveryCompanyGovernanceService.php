<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Filament\Support\AdminDeliveryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Delivery\Jobs\RestrictCompanyDispatchJob;
use Modules\Delivery\Models\DeliveryCompany;

/** Platform eligibility control, independent of finance and existing safety holds. */
final class DeliveryCompanyGovernanceService
{
    public function setDispatchPaused(DeliveryCompany $company, bool $pause, string $reason): DeliveryCompany
    {
        $actorId = auth()->id();
        abort_unless($actorId !== null && AdminDeliveryAccess::allowsFor((int) $actorId, 'delivery_companies.view')
            && AdminDeliveryAccess::allowsFor((int) $actorId, 'delivery_companies.update'), 403);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => __('delivery_admin.governance.invalid_reason')]);
        }
        return DB::transaction(function () use ($company, $pause, $reason, $actorId): DeliveryCompany {
            $locked = DeliveryCompany::query()->lockForUpdate()->findOrFail($company->id);
            abort_unless(AdminDeliveryAccess::allowsFor((int) $actorId, 'delivery_companies.view')
                && AdminDeliveryAccess::allowsFor((int) $actorId, 'delivery_companies.update'), 403);
            if (($locked->platform_dispatch_paused_at !== null) === $pause) {
                return $locked;
            }
            $locked->forceFill([
                'platform_dispatch_paused_at' => $pause ? now() : null,
                'platform_dispatch_pause_reason' => $pause ? $reason : null,
            ])->save();
            activity('delivery_company_governance')->performedOn($locked)->causedBy(auth()->user())
                ->withProperties(['paused' => $pause, 'reason' => $reason])
                ->log($pause ? 'delivery_company_dispatch_paused' : 'delivery_company_dispatch_resumed');
            if ($pause) {
                RestrictCompanyDispatchJob::dispatch($locked->id)->afterCommit();
            }
            return $locked;
        }, 3);
    }
}
