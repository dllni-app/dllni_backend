<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Filament\Support\AdminDeliveryAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryFinancialTransaction;

final class DeliveryCollectionService
{
    public function __construct(
        private readonly FinancialLedgerService $ledgerService,
        private readonly FinancialSuspensionService $suspensionService,
        private readonly DeliveryNotificationService $notifications,
    ) {}

    public function recordManualCollection(
        DeliveryCompany $company,
        string|float $amount,
        ?string $note = null,
        ?int $recordedByUserId = null,
        ?string $settlementIntent = null,
        ?string $expectedBalance = null,
        ?string $currency = null,
        ?string $evidenceReference = null,
        bool $evidenceReviewed = false,
    ): DeliveryFinancialTransaction {
        abort_unless($recordedByUserId !== null && auth()->id() !== null && (int) auth()->id() === $recordedByUserId
            && AdminDeliveryAccess::allowsFor($recordedByUserId, 'delivery_companies.update')
            && AdminDeliveryAccess::allowsFor($recordedByUserId, 'platform_finance.view')
            && AdminDeliveryAccess::allowsFor($recordedByUserId, 'platform_finance.update'), 403);
        if ($settlementIntent === null || ! Str::isUuid($settlementIntent)
            || $currency !== (string) config('delivery.pricing.default_currency', 'SYP')
            || $expectedBalance === null || ($note !== null && mb_strlen($note) > 1000)) {
            throw new InvalidArgumentException('Invalid settlement submission. Reload the account.');
        }

        if (! $evidenceReviewed) {
            throw new InvalidArgumentException('Review actual settlement evidence before recording collection.');
        }
        $evidenceReference = FinancialLedgerService::normalizeSettlementEvidence($evidenceReference);
        try {
            return DB::transaction(function () use ($company, $amount, $note, $recordedByUserId, $settlementIntent, $expectedBalance, $evidenceReference): DeliveryFinancialTransaction {
                abort_unless(AdminDeliveryAccess::allowsFor($recordedByUserId, 'delivery_companies.update')
                    && AdminDeliveryAccess::allowsFor($recordedByUserId, 'platform_finance.view')
                    && AdminDeliveryAccess::allowsFor($recordedByUserId, 'platform_finance.update'), 403);
                $transaction = $this->ledgerService->recordCollectionCredit(
                    company: $company,
                    amount: $amount,
                    note: $note,
                    createdByUserId: $recordedByUserId,
                    settlementIntent: $settlementIntent,
                    expectedBalance: $expectedBalance,
                    evidenceReference: $evidenceReference,
                    evidenceReviewed: true,
                );
                if ($transaction->wasRecentlyCreated) {
                    $this->suspensionService->evaluateCompanyAccount($transaction->account, $company);
                    activity('delivery_finance')->performedOn($company)->causedBy(auth()->user())
                        ->withProperties(['company_id' => $company->id, 'currency' => $transaction->account->currency,
                            'transaction_id' => $transaction->id,
                            'evidence_reference' => $evidenceReference, 'verification' => 'manual_finance_review'])
                        ->log('delivery_settlement_recorded');
                    DB::afterCommit(fn () => $this->notifications->notifyCollectionPosted($company, (float) $transaction->amount, $note));
                }

                return $transaction;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // Different account locks can race on the global submission identity.
            // The losing transaction rolls back; only an exact replay succeeds.
            $existing = $this->ledgerService->existingCollection($company, $currency, $amount, $note, $recordedByUserId, $settlementIntent, evidenceReference: $evidenceReference);
            if ($existing !== null) {
                return $existing;
            }
            if (DeliveryFinancialTransaction::query()->where('settlement_evidence_key', hash('sha256', $evidenceReference))->exists()) {
                throw new InvalidArgumentException('This settlement evidence is already recorded.', previous: $exception);
            }
            throw $exception;
        }
    }
}
