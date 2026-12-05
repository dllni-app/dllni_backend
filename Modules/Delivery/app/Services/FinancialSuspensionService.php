<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use Illuminate\Support\Facades\DB;
use Modules\Delivery\Jobs\RestrictCompanyDispatchJob;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryFinancialAccount;

final class FinancialSuspensionService
{
    public function __construct(private readonly DeliveryNotificationService $notifications) {}

    public function evaluateCompanyAccount(DeliveryFinancialAccount $account, DeliveryCompany $company): void
    {
        DB::transaction(function () use ($account, $company): void {
            // Account -> company. Never lock orders or driver rows in this transaction.
            $account = DeliveryFinancialAccount::query()->where('owner_type', DeliveryCompany::class)
                ->where('owner_id', $company->id)->lockForUpdate()->findOrFail($account->id);
            $company = DeliveryCompany::query()->lockForUpdate()->findOrFail($company->id);
            $restricted = (float) $account->financial_limit > 0 && (float) $account->current_balance >= (float) $account->financial_limit;
            $wasFinancial = $account->is_suspended && $account->suspension_reason === 'financial';
            if ($restricted) {
                if (! $account->is_suspended || $wasFinancial) {
                    $account->forceFill(['is_suspended' => true, 'suspension_reason' => 'financial', 'suspended_at' => $account->suspended_at ?? now()])->save();
                }
                if (! $company->is_suspended) {
                    $company->forceFill(['is_suspended' => true, 'suspension_reason' => 'financial', 'suspended_until' => null])->save();
                }
                // Never overwrite driver or independent company suspension provenance.
                RestrictCompanyDispatchJob::dispatch($company->id)->afterCommit();
                if (! $wasFinancial) {
                    $this->notifications->notifyFinancialSuspension($company);
                }
                return;
            }
            if ($wasFinancial) {
                $account->forceFill(['is_suspended' => false, 'suspension_reason' => null, 'suspended_at' => null])->save();
            }
            $otherRestrictedAccount = DeliveryFinancialAccount::query()->where('owner_type', DeliveryCompany::class)->where('owner_id', $company->id)
                ->whereKeyNot($account->id)->where(fn ($q) => $q->where(fn ($s) => $s->where('is_suspended', true)->where('suspension_reason', 'financial'))
                    ->orWhere(fn ($l) => $l->where('financial_limit', '>', 0)->whereColumn('current_balance', '>=', 'financial_limit')))->exists();
            if (! $otherRestrictedAccount && $company->is_suspended && $company->suspension_reason === 'financial') {
                $company->forceFill(['is_suspended' => false, 'suspension_reason' => null, 'suspended_until' => null])->save();
                $this->notifications->notifyFinancialReactivation($company);
            }
            // Legacy driver holds may have overwritten an independent hold. Do not auto-clear them.
            // The reconciliation report exposes these markers for authorized platform review.
        }, 3);
    }
}
