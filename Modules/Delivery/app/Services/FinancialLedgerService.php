<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Models\Dispute;
use App\Services\Payments\ShamCashAmount;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Delivery\Enums\DeliveryFinancialDirection;
use Modules\Delivery\Enums\DeliveryFinancialTransactionType;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;

final class FinancialLedgerService
{
    public function ensureAccount(Model $owner, ?string $currency = null): DeliveryFinancialAccount
    {
        $currency ??= (string) config('delivery.pricing.default_currency', 'SYP');

        $defaults = [
            'current_balance' => 0,
            'financial_limit' => 0,
        ];

        if ($owner instanceof DeliveryCompany) {
            $defaults['financial_limit'] = $owner->financial_limit;
        }

        return DeliveryFinancialAccount::query()->firstOrCreate(
            [
                'owner_type' => $owner::class,
                'owner_id' => $owner->id,
                'currency' => $currency,
            ],
            $defaults,
        );
    }

    public function accountForCompany(DeliveryCompany $company, ?string $currency = null): DeliveryFinancialAccount
    {
        $account = $this->ensureAccount($company, $currency);

        if ((float) $account->financial_limit !== (float) $company->financial_limit) {
            $account->forceFill(['financial_limit' => $company->financial_limit])->save();
        }

        return $account->fresh();
    }

    public function recordOrderFeeDebit(DeliveryOrder $order): ?DeliveryFinancialTransaction
    {
        $company = $order->company;

        if (! $company instanceof DeliveryCompany) {
            $company = DeliveryCompany::query()->findOrFail($order->company_id);
        }

        $this->accountForCompany($company, $order->currency);

        $alreadyRecorded = DeliveryFinancialTransaction::query()
            ->where('reference_type', DeliveryOrder::class)
            ->where('reference_id', $order->id)
            ->where('transaction_type', DeliveryFinancialTransactionType::OrderFeeDebit->value)
            ->exists();

        if ($alreadyRecorded) {
            return null;
        }

        $fee = (float) $order->delivery_fee;

        if ($fee <= 0) {
            return null;
        }

        return $this->recordTransaction(
            owner: $company,
            transactionType: DeliveryFinancialTransactionType::OrderFeeDebit->value,
            direction: DeliveryFinancialDirection::Debit->value,
            amount: $fee,
            referenceType: DeliveryOrder::class,
            referenceId: $order->id,
            note: "Delivery fee for order {$order->order_number}",
            metadata: [
                'orderNumber' => $order->order_number,
                'currency' => $order->currency,
            ],
            currency: $order->currency,
        );
    }

    public function recordDisputePenaltyDebit(
        DeliveryCompany $company,
        Dispute $dispute,
        float $amount,
        ?int $createdByUserId = null,
    ): ?DeliveryFinancialTransaction {
        if ($amount <= 0) {
            return null;
        }

        $this->accountForCompany($company);

        $alreadyRecorded = DeliveryFinancialTransaction::query()
            ->where('reference_type', Dispute::class)
            ->where('reference_id', $dispute->id)
            ->where('transaction_type', DeliveryFinancialTransactionType::DisputePenaltyDebit->value)
            ->exists();

        if ($alreadyRecorded) {
            return null;
        }

        return $this->recordTransaction(
            owner: $company,
            transactionType: DeliveryFinancialTransactionType::DisputePenaltyDebit->value,
            direction: DeliveryFinancialDirection::Debit->value,
            amount: $amount,
            referenceType: Dispute::class,
            referenceId: $dispute->id,
            note: "Dispute penalty for ticket {$dispute->ticket_number}",
            metadata: [
                'ticketNumber' => $dispute->ticket_number,
                'bookingType' => $dispute->booking_type,
                'bookingId' => $dispute->booking_id,
            ],
            createdByUserId: $createdByUserId,
        );
    }

    public function recordCollectionCredit(
        DeliveryCompany $company,
        string|float $amount,
        ?string $note = null,
        ?int $createdByUserId = null,
        ?string $settlementIntent = null,
        ?string $expectedBalance = null,
        ?string $evidenceReference = null,
        bool $evidenceReviewed = false,
    ): DeliveryFinancialTransaction {
        abort_unless($createdByUserId !== null && (int) auth()->id() === $createdByUserId
            && \App\Filament\Support\AdminDeliveryAccess::allowsFor($createdByUserId, 'delivery_companies.update')
            && \App\Filament\Support\AdminDeliveryAccess::allowsFor($createdByUserId, 'platform_finance.view')
            && \App\Filament\Support\AdminDeliveryAccess::allowsFor($createdByUserId, 'platform_finance.update'), 403);
        if (! $evidenceReviewed) {
            throw new InvalidArgumentException('Review actual settlement evidence before recording collection.');
        }
        $evidenceReference = self::normalizeSettlementEvidence($evidenceReference);
        $amount = self::collectionAmount($amount);
        $currency = (string) config('delivery.pricing.default_currency', 'SYP');
        $note ??= 'Manual collection';
        if ($settlementIntent === null || $expectedBalance === null || $createdByUserId === null) {
            throw new InvalidArgumentException('Collection requires an authorized actor, balance and submission identity.');
        }
        if ($settlementIntent !== null) {
            if (! Str::isUuid($settlementIntent)) {
                throw new InvalidArgumentException('Invalid settlement submission identity.');
            }
            $settlementIntent = strtolower($settlementIntent);
            $existing = $this->existingCollection($company, $currency, $amount, $note, $createdByUserId, $settlementIntent, evidenceReference: $evidenceReference);
            if ($existing !== null) {
                return $existing;
            }
        }

        $this->accountForCompany($company, $currency);

        return $this->recordTransaction(
            owner: $company,
            transactionType: DeliveryFinancialTransactionType::CollectionCredit->value,
            direction: DeliveryFinancialDirection::Credit->value,
            amount: $amount,
            note: $note,
            metadata: ['source' => 'admin_collection'],
            createdByUserId: $createdByUserId,
            currency: $currency,
            settlementIntent: $settlementIntent,
            expectedBalance: $expectedBalance,
            evidenceReference: $evidenceReference,
            evidenceReviewed: $evidenceReviewed,
        );
    }

    public function existingCollection(
        DeliveryCompany $company, string $currency, string|float $amount, ?string $note, ?int $actorId, string $intent, bool $lock = false, ?string $evidenceReference = null,
    ): ?DeliveryFinancialTransaction {
        $existing = DeliveryFinancialTransaction::query()->with('account')->where('settlement_intent', strtolower($intent))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($existing === null) {
            return null;
        }

        if ($existing->transaction_type !== DeliveryFinancialTransactionType::CollectionCredit->value
            || $existing->direction !== DeliveryFinancialDirection::Credit->value
            || $existing->account?->owner_type !== DeliveryCompany::class
            || (int) $existing->account?->owner_id !== (int) $company->id
            || $existing->account?->currency !== $currency
            || $existing->amount !== self::collectionAmount($amount)
            || $existing->settlement_evidence_reference !== self::normalizeSettlementEvidence($evidenceReference)
            || $existing->note !== ($note ?? 'Manual collection')
            || (int) $existing->created_by_user_id !== (int) $actorId) {
            throw new InvalidArgumentException('Settlement submission conflicts with a recorded transaction.');
        }

        return $existing;
    }

    /**
     * One conservative global namespace for actual externally issued receipts.
     * Include issuer/account identifier in the canonical reference. Do not use
     * a generated submission UUID as receipt evidence. Manual review is not a
     * claim of an automated bank/provider verification.
     */
    public static function normalizeSettlementEvidence(?string $reference): string
    {
        $reference = strtoupper(trim($reference ?? ''));
        if (strlen($reference) > 160 || preg_match('/^[A-Z0-9][A-Z0-9._\/-]*:[A-Z0-9][A-Z0-9._\/:-]*$/D', $reference) !== 1) {
            throw new InvalidArgumentException('Enter a canonical external receipt reference (issuer/account and receipt number).');
        }
        return $reference;
    }

    private static function collectionAmount(string|float $amount): string
    {
        $exact = ShamCashAmount::positive((string) $amount);
        if (ShamCashAmount::minorUnits($exact) > 99999999999999) {
            throw new InvalidArgumentException('Collection amount exceeds ledger precision.');
        }

        return $exact;
    }

    private static function signedMinor(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        $minor = ShamCashAmount::minorUnits(ltrim($amount, '-'));

        return $negative ? -$minor : $minor;
    }

    public function recordTransaction(
        Model $owner,
        string $transactionType,
        string $direction,
        string|float $amount,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $note = null,
        ?array $metadata = null,
        ?int $createdByUserId = null,
        ?string $currency = null,
        ?string $settlementIntent = null,
        ?string $expectedBalance = null,
        ?string $evidenceReference = null,
        bool $evidenceReviewed = false,
    ): ?DeliveryFinancialTransaction {
        $currency ??= (string) config('delivery.pricing.default_currency', 'SYP');
        if ($transactionType === DeliveryFinancialTransactionType::CollectionCredit->value) {
            if (! $evidenceReviewed) {
                throw new InvalidArgumentException('Review actual settlement evidence before recording collection.');
            }
            $evidenceReference = self::normalizeSettlementEvidence($evidenceReference);
            abort_unless($createdByUserId !== null && (int) auth()->id() === $createdByUserId
                && \App\Filament\Support\AdminDeliveryAccess::allowsFor($createdByUserId, 'delivery_companies.update')
                && \App\Filament\Support\AdminDeliveryAccess::allowsFor($createdByUserId, 'platform_finance.view')
                && \App\Filament\Support\AdminDeliveryAccess::allowsFor($createdByUserId, 'platform_finance.update'), 403);
            if ($settlementIntent === null || $expectedBalance === null || $currency !== (string) config('delivery.pricing.default_currency', 'SYP')
                || strtolower($settlementIntent) === strtolower($evidenceReference)) {
                throw new InvalidArgumentException('Collection requires distinct settlement evidence and submission identity.');
            }
        } elseif ($evidenceReference !== null || $settlementIntent !== null) {
            throw new InvalidArgumentException('Settlement evidence is only applicable to collection credits.');
        }
        return DB::transaction(function () use ($owner, $transactionType, $direction, $amount, $referenceType, $referenceId, $note, $metadata, $createdByUserId, $currency, $settlementIntent, $expectedBalance, $evidenceReference) {
            $account = DeliveryFinancialAccount::query()
                ->lockForUpdate()
                ->where('owner_type', $owner::class)
                ->where('owner_id', $owner->id)
                ->where('currency', $currency)
                ->firstOrFail();

            if ($settlementIntent !== null) {
                if (! $owner instanceof DeliveryCompany || $transactionType !== DeliveryFinancialTransactionType::CollectionCredit->value
                    || $direction !== DeliveryFinancialDirection::Credit->value || ! Str::isUuid($settlementIntent)) {
                    throw new InvalidArgumentException('Invalid settlement submission.');
                }
                $existing = $this->existingCollection($owner, $currency, $amount, $note, $createdByUserId, $settlementIntent, true, $evidenceReference);
                if ($existing !== null) {
                    return $existing;
                }
                if (DeliveryFinancialTransaction::query()->where('settlement_evidence_key', hash('sha256', $evidenceReference))->exists()) {
                    throw new InvalidArgumentException('This settlement evidence is already recorded.');
                }
            }

            // The account lock serializes posting. Only types that already have
            // one canonical effect per source are deduplicated; adjustments and
            // separate authorized settlement intents remain distinct postings.
            if ($referenceType !== null && $referenceId !== null && in_array($transactionType, [
                DeliveryFinancialTransactionType::OrderFeeDebit->value,
                DeliveryFinancialTransactionType::DisputePenaltyDebit->value,
            ], true)) {
                $existing = DeliveryFinancialTransaction::query()
                    ->where('reference_type', $referenceType)->where('reference_id', $referenceId)
                    ->where('transaction_type', $transactionType)->lockForUpdate()->first(['id']);
                if ($existing !== null) {
                    return null;
                }
            }

            $balanceBefore = $account->current_balance;
            if ($transactionType === DeliveryFinancialTransactionType::CollectionCredit->value) {
                $amount = self::collectionAmount($amount);
                $before = self::signedMinor($balanceBefore);
                if ($expectedBalance !== null && self::signedMinor($expectedBalance) !== $before) {
                    throw new InvalidArgumentException('The account balance changed. Review the current balance.');
                }
                // Preserve existing overpayment semantics; do not introduce new
                // commercial rules. Enforce the actual DECIMAL(14,2) boundary.
                $after = $before - ShamCashAmount::minorUnits($amount);
                if (abs($after) > 99999999999999) {
                    throw new InvalidArgumentException('Resulting balance exceeds ledger precision.');
                }
                $balanceAfter = ($after < 0 ? '-' : '').ShamCashAmount::fromMinorUnits(abs($after));
            } else {
                $balanceAfter = $direction === 'debit' ? $balanceBefore + $amount : $balanceBefore - $amount;
            }

            $transaction = DeliveryFinancialTransaction::query()->create([
                'account_id' => $account->id,
                'transaction_type' => $transactionType,
                'direction' => $direction,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'settlement_intent' => $settlementIntent === null ? null : strtolower($settlementIntent),
                'settlement_evidence_reference' => $evidenceReference,
                'settlement_evidence_key' => $evidenceReference === null ? null : hash('sha256', $evidenceReference),
                'note' => $note,
                'metadata' => $metadata,
                'created_by_user_id' => $createdByUserId,
            ]);

            $account->forceFill(['current_balance' => $balanceAfter])->save();

            return $transaction;
        }, 3);
    }
}
