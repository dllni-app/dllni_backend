<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read the account transaction ledger, compare exact immutable identities,
 * and never infer a refund intent or a payable from an unmatched transfer.
 */
final readonly class PaymentReconciliationService
{
    public function __construct(private ShamCashClient $client) {}

    public function run(): int
    {
        if (config('shamcash.reconciliation_enabled') !== true || config('shamcash.sandbox_enabled') !== true
            || ! app()->environment('local', 'testing', 'staging') || config('telescope.enabled') === true
            || ! Schema::hasTable('customer_payment_provider_transactions')) {
            return 0;
        }
        $account = ShamCashAccount::sandbox();
        // The persisted, monotonically increasing page rows are the cursor.
        // Never advance past a malformed page or a row that was not committed.
        $after = (int) DB::table('customer_payment_provider_transactions')
            ->where('provider_account', $account)->max('tran_id');
        $rows = ShamCashTransactionEvidence::page($this->client->getTransactions($after, 100), $after, 100);
        if (! hash_equals($account, ShamCashAccount::sandbox())) {
            throw new RuntimeException('Reconciliation account changed.');
        }
        foreach ($rows as $row) {
            $this->observe($account, $row);
            $this->match($account, $row['tran_id']);
        }
        // A provider transaction may precede its locally persisted response.
        // Recheck bounded local evidence without polling individual bills.
        $pending = DB::table('customer_payment_provider_transactions')->where('provider_account', $account)
            ->whereIn('state', ['pending', 'unmatched'])->orderBy('updated_at')->orderBy('id')->limit(100)->pluck('tran_id');
        foreach ($pending as $id) {
            $this->match($account, (int) $id);
        }

        return count($rows);
    }

    /** Match only evidence already acquired by the authenticated provider client. */
    public function match(string $account, int $tranId): void
    {
        if (! Schema::hasTable('customer_payment_provider_transactions')) {
            return;
        }
        $row = DB::table('customer_payment_provider_transactions')->where('provider_account', $account)
            ->where('tran_id', $tranId)->first();
        if ($row === null || $row->state === 'matched') {
            return;
        }
        $candidate = DB::table('customer_payment_attempts')->where('provider_account', $account)
            ->where('bill_no', $row->bill_no)->first();
        if ($candidate === null) {
            DB::table('customer_payment_provider_transactions')->where('id', $row->id)
                ->whereIn('state', ['pending', 'unmatched'])->update([
                    'state' => 'unmatched', 'exception_code' => 'PROVIDER_BILL_NOT_MAPPED', 'updated_at' => now(),
                ]);

            return;
        }
        DB::transaction(function () use ($candidate, $row, $account, $tranId): void {
            // Match using the same aggregate lock order as reservation/execution.
            $checkout = DB::table('customer_payment_checkouts')->where('id', $candidate->checkout_id)->lockForUpdate()->first();
            $attempt = DB::table('customer_payment_attempts')->where('id', $candidate->id)->lockForUpdate()->first();
            $refunds = DB::table('customer_payment_refunds')->where('checkout_id', $candidate->checkout_id)
                ->lockForUpdate()->get();
            $evidence = DB::table('customer_payment_provider_transactions')->where('id', $row->id)->lockForUpdate()->first();
            if ($evidence === null || $evidence->state === 'matched') {
                return;
            }
            if ($evidence->state === 'conflict') {
                if ($checkout !== null) {
                    $this->flagCheckout($checkout, $evidence->exception_code ?? 'PROVIDER_TRANSACTION_ID_CONFLICT');
                }

                return;
            }
            if ($checkout === null || $attempt === null || $attempt->provider_account !== $account
                || $attempt->bill_no !== $evidence->bill_no
                || (int) $evidence->currency_id !== (int) $checkout->currency_id) {
                $this->conflict($evidence, $checkout, 'PROVIDER_TRANSACTION_MAPPING_MISMATCH');

                return;
            }
            if ((int) $evidence->tran_type_id === 1) {
                if (ShamCashAmount::normalize((string) $evidence->amount) !== ShamCashAmount::normalize((string) $checkout->amount)
                    || ($attempt->provider_tran_id !== null && $attempt->provider_tran_id !== (string) $tranId)
                    || DB::table('customer_payment_refunds')->where('provider_account', $account)
                        ->where('provider_tran_id', (string) $tranId)->exists()) {
                    $this->conflict($evidence, $checkout, 'PROVIDER_COLLECTION_MISMATCH');
                } elseif ($attempt->mapping_verified && $attempt->state === 'paid'
                    && (int) $attempt->provider_status === ShamCashBillStatus::Paid->value
                    && $attempt->provider_tran_id === (string) $tranId) {
                    $this->result($evidence->id, 'matched', null, $checkout->id);
                } else {
                    // Do not use a transaction listing to bypass callback/fallback
                    // or to create an order on an ambiguous/expired checkout.
                    $this->result($evidence->id, 'unmatched', 'COLLECTION_EVIDENCE_REQUIRES_REVIEW', $checkout->id);
                }

                return;
            }
            $refund = $refunds->first(fn ($item): bool => $item->provider_account === $account
                && $item->provider_tran_id === (string) $tranId);
            if ($refund === null) {
                // Never associate an unknown refund by amount, even if unique.
                $this->result($evidence->id, 'unmatched', 'REFUND_TRANSACTION_NOT_MAPPED', $checkout->id);
                if (! $refunds->contains(fn ($item): bool => in_array($item->state, ['executing', 'unknown', 'submitted', 'review_required'], true))) {
                    $this->flagCheckout($checkout, 'UNEXPECTED_PROVIDER_REFUND');
                }

                return;
            }
            if ((int) $refund->currency_id !== (int) $evidence->currency_id
                || ShamCashAmount::normalize((string) $refund->amount) !== ShamCashAmount::normalize((string) $evidence->amount)
                || ! $attempt->mapping_verified || $attempt->state !== 'paid'
                || $attempt->provider_tran_id === null || (int) $attempt->provider_status !== ShamCashBillStatus::Paid->value
                || DB::table('customer_payment_attempts')->where('provider_account', $account)
                    ->where('provider_tran_id', (string) $tranId)->exists()) {
                $this->conflict($evidence, $checkout, 'PROVIDER_REFUND_MISMATCH', $refund);

                return;
            }
            if (! in_array($refund->state, ['submitted', 'confirmed'], true) || $checkout->exception_code !== null
                || ! in_array($checkout->state, ['completed', 'unfulfilled_refund_pending', 'refunded'], true)
                || DB::table('customer_payment_events')->where('provider_account', $account)
                    ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
                $this->result($evidence->id, 'unmatched', 'REFUND_EVIDENCE_REQUIRES_REVIEW', $checkout->id, $refund->id);

                return;
            }
            $remaining = ShamCashAmount::minorUnits((string) $checkout->amount);
            $allocation = DB::table('customer_payment_allocations')->where('id', $refund->allocation_id)
                ->where('checkout_id', $checkout->id)->first();
            if ($allocation === null || (int) $allocation->currency_id !== (int) $checkout->currency_id) {
                $this->conflict($evidence, $checkout, 'REFUND_ALLOCATION_MISMATCH', $refund);

                return;
            }
            $allocationRemaining = ShamCashAmount::minorUnits((string) $allocation->amount);
            $reservedRemaining = $remaining;
            foreach ($refunds as $item) {
                $minor = ShamCashAmount::minorUnits(ShamCashAmount::positive((string) $item->amount));
                if ($minor > $reservedRemaining || ($item->allocation_id === $allocation->id && $minor > $allocationRemaining)
                    || (int) $item->currency_id !== (int) $checkout->currency_id) {
                    $this->conflict($evidence, $checkout, 'REFUND_BALANCE_INVALID', $refund);

                    return;
                }
                $reservedRemaining -= $minor;
                if ($item->allocation_id === $allocation->id) {
                    $allocationRemaining -= $minor;
                }
                if ($item->state === 'confirmed' || $item->id === $refund->id) {
                    $remaining -= $minor;
                }
            }
            if ($refund->state === 'submitted') {
                DB::table('customer_payment_refunds')->where('id', $refund->id)->update([
                    'state' => 'confirmed', 'confirmed_at' => now(), 'exception_code' => null, 'updated_at' => now(),
                ]);
            }
            $this->result($evidence->id, 'matched', null, $checkout->id, $refund->id);
            // Do not remove historical fulfilled receipts. Only release the
            // compensation subject once its entire payment is returned.
            if ($checkout->state === 'unfulfilled_refund_pending' && $remaining === 0
                && $checkout->receipt === null && $allocation->target_type === 'unfulfilled_checkout'
                && $allocation->target_id === $checkout->id) {
                DB::table('customer_payment_checkouts')->where('id', $checkout->id)->update([
                    'state' => 'refunded', 'active_subject' => null, 'updated_at' => now(),
                ]);
            }
        }, 3);
    }

    private function observe(string $account, array $row): void
    {
        DB::transaction(function () use ($account, $row): void {
            $key = ['provider_account' => $account, 'tran_id' => $row['tran_id']];
            DB::table('customer_payment_provider_transactions')->insertOrIgnore($key + $row + [
                'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stored = DB::table('customer_payment_provider_transactions')->where($key)->lockForUpdate()->first();
            if ($stored === null) {
                throw new RuntimeException('Provider transaction was not persisted.');
            }
            if ($stored->bill_no !== $row['bill_no'] || (int) $stored->tran_type_id !== $row['tran_type_id']
                || (int) $stored->currency_id !== $row['currency_id']
                || ShamCashAmount::normalize((string) $stored->amount) !== $row['amount']) {
                $this->result($stored->id, 'conflict', 'PROVIDER_TRANSACTION_ID_CONFLICT');
            }
        }, 3);
    }

    private function conflict(object $evidence, ?object $checkout, string $code, ?object $refund = null): void
    {
        $this->result($evidence->id, 'conflict', $code, $checkout?->id, $refund?->id);
        if ($checkout !== null) {
            $this->flagCheckout($checkout, $code);
        }
        if ($refund?->state === 'submitted') {
            DB::table('customer_payment_refunds')->where('id', $refund->id)->update([
                'state' => 'review_required', 'exception_code' => $code, 'updated_at' => now(),
            ]);
        }
    }

    private function flagCheckout(object $checkout, string $code): void
    {
        if ($checkout->exception_code === null) {
            DB::table('customer_payment_checkouts')->where('id', $checkout->id)->update([
                'exception_code' => $code, 'updated_at' => now(),
            ]);
        }
    }

    private function result(int $id, string $state, ?string $code, ?string $checkout = null, ?string $refund = null): void
    {
        $data = ['state' => $state, 'exception_code' => $code, 'updated_at' => now()];
        if ($checkout !== null) {
            $data['checkout_id'] = $checkout;
        }
        if ($refund !== null) {
            $data['refund_id'] = $refund;
        }
        DB::table('customer_payment_provider_transactions')->where('id', $id)->update($data);
    }
}
