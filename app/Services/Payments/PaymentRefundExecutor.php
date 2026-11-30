<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** Execute only existing domain-authorized reservations, never arbitrary amounts. */
final readonly class PaymentRefundExecutor
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private ShamCashClient $client) {}

    public function run(): void
    {
        if (! self::enabled() || ! Schema::hasColumn('customer_payment_refunds', 'execution_attempts')) {
            return;
        }
        // An interrupted claim is uncertain, not a new refund intent.
        DB::table('customer_payment_refunds')->where('state', 'executing')
            ->where('execution_claimed_at', '<=', now()->subMinutes(2))
            ->where('execution_attempts', '>=', self::MAX_ATTEMPTS)
            ->update(['state' => 'review_required', 'exception_code' => 'REFUND_RETRY_EXHAUSTED', 'updated_at' => now()]);
        DB::table('customer_payment_refunds')->where('state', 'executing')
            ->where('execution_claimed_at', '<=', now()->subMinutes(2))
            ->where('execution_attempts', '<', self::MAX_ATTEMPTS)
            ->update(['state' => 'unknown', 'exception_code' => 'REFUND_EXECUTION_INTERRUPTED',
                'retry_at' => now(), 'updated_at' => now()]);

        // Select only the oldest unresolved intent on each bill. A stuck
        // reservation on one bill must not starve other bills.
        $ids = DB::table('customer_payment_refunds as r')
            ->whereIn('r.state', ['reserved', 'unknown'])
            ->where('r.execution_attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('r.retry_at')->orWhere('r.retry_at', '<=', now()))
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('customer_payment_refunds as other')
                    ->whereColumn('other.checkout_id', 'r.checkout_id')->whereColumn('other.id', '!=', 'r.id')
                    ->where(function ($q): void {
                        $q->whereIn('other.state', ['executing', 'submitted', 'review_required'])
                            ->orWhere(function ($q): void {
                                $q->whereIn('other.state', ['reserved', 'unknown'])
                                    ->where(function ($q): void {
                                        $q->whereColumn('other.created_at', '<', 'r.created_at')
                                            ->orWhere(fn ($q) => $q->whereColumn('other.created_at', 'r.created_at')
                                                ->whereColumn('other.id', '<', 'r.id'));
                                    });
                            });
                    });
            })->orderBy('r.created_at')->orderBy('r.id')->limit(5)->pluck('r.id');
        foreach ($ids as $id) {
            try {
                $this->execute($id);
            } catch (Throwable) {
                Log::warning('Customer refund retained for reconciliation.', ['refund_id' => $id]);
            }
        }
    }

    public function execute(string $refundId): void
    {
        if (! self::enabled()) {
            return;
        }
        $account = ShamCashAccount::sandbox();
        $candidate = DB::table('customer_payment_refunds')->where('id', $refundId)->first();
        if ($candidate === null) {
            return;
        }
        $claim = DB::transaction(function () use ($candidate, $account): ?array {
            [$checkout, $attempt, $refund] = $this->locked($candidate);
            if ($refund === null || ! in_array($refund->state, ['reserved', 'unknown'], true)
                || (int) $refund->execution_attempts >= self::MAX_ATTEMPTS
                || ($refund->retry_at !== null && now()->lt(Carbon::parse($refund->retry_at)))) {
                return null;
            }
            if ($attempt === null || ! hash_equals($attempt->provider_account, $account)
                || ($refund->provider_account !== null && ! hash_equals($refund->provider_account, $account))) {
                // Do not send a historical bill to a different configured account.
                $this->review($refund->id, 'REFUND_PROVIDER_ACCOUNT_MISMATCH');

                return null;
            }
            if (DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
                return null;
            }
            if (! $this->eligible($checkout, $attempt, $refund)
                || DB::table('customer_payment_provider_transactions')->where('provider_account', $account)
                    ->where('bill_no', $attempt->bill_no)->where('state', 'conflict')->exists()
                || ($refund->state === 'reserved' && DB::table('customer_payment_provider_transactions')
                    ->where('provider_account', $account)->where('bill_no', $attempt->bill_no)
                    ->where('tran_type_id', 2)->where('state', '!=', 'matched')->exists())) {
                $this->review($refund->id, 'REFUND_EVIDENCE_INVALID');

                return null;
            }
            if (DB::table('customer_payment_refunds')->where('checkout_id', $checkout->id)
                ->where('id', '!=', $refund->id)->whereIn('state', ['executing', 'submitted', 'unknown', 'review_required'])->exists()) {
                return null;
            }
            $number = (int) $refund->execution_attempts + 1;
            DB::table('customer_payment_refunds')->where('id', $refund->id)->update([
                'provider_account' => $account, 'state' => 'executing', 'execution_attempts' => $number,
                'execution_claimed_at' => now(), 'retry_at' => null, 'exception_code' => null, 'updated_at' => now(),
            ]);

            return [$candidate, $number, $attempt->bill_no, ShamCashAmount::positive((string) $refund->amount),
                $refund->provider_idempotency_key, $account];
        }, 3);
        if ($claim === null) {
            return;
        }
        // The claim and immutable original key must be durable before money
        // crosses the boundary, including when invoked in an outer transaction.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->send(...$claim));
        } else {
            $this->send(...$claim);
        }
    }

    private static function enabled(): bool
    {
        return config('shamcash.refunds_enabled') === true && config('shamcash.reconciliation_enabled') === true
            && config('shamcash.sandbox_enabled') === true
            && app()->environment('local', 'testing', 'staging') && config('telescope.enabled') !== true;
    }

    private function send(object $candidate, int $number, string $bill, string $amount, string $key, string $account): void
    {
        $ready = DB::transaction(function () use ($candidate, $number, $bill, $amount, $key, $account): bool {
            [$checkout, $attempt, $refund] = $this->locked($candidate);
            if (! $this->ownsClaim($refund, $number)) {
                return false;
            }
            if ($attempt === null || $attempt->provider_account !== $account || $attempt->bill_no !== $bill
                || $refund->provider_idempotency_key !== $key || ShamCashAmount::normalize((string) $refund->amount) !== $amount
                || ! $this->eligible($checkout, $attempt, $refund)) {
                $this->review($refund->id, 'REFUND_EVIDENCE_CHANGED_BEFORE_SEND');

                return false;
            }

            return true;
        }, 3);
        if (! $ready) {
            return;
        }
        try {
            if (! self::enabled() || ! hash_equals($account, ShamCashAccount::sandbox())) {
                throw new RuntimeException('Refund configuration changed.');
            }
            $response = $this->client->refundBill($bill, $amount, $key);
            if (! $response->successful()) {
                $this->finishFailure($candidate, $number, 'REFUND_PROVIDER_REJECTED', false);

                return;
            }
            $id = ShamCashTransactionEvidence::refundId($response);
            // The documented response contains a transaction identity.
            // It is not yet independently matched money evidence.
        } catch (Throwable) {
            $this->finishFailure($candidate, $number, 'REFUND_OUTCOME_UNKNOWN', true);

            return;
        }
        DB::transaction(function () use ($candidate, $number, $id, $account): void {
            [$checkout, $attempt, $refund] = $this->locked($candidate);
            if (! $this->ownsClaim($refund, $number)) {
                return;
            }
            $duplicate = DB::table('customer_payment_attempts')->where('provider_account', $account)
                ->where('provider_tran_id', (string) $id)->exists()
                || DB::table('customer_payment_refunds')->where('provider_account', $account)
                    ->where('provider_tran_id', (string) $id)->where('id', '!=', $refund->id)->exists();
            if ($duplicate || $attempt === null || ! hash_equals($attempt->provider_account, $account)) {
                $this->review($refund->id, 'REFUND_TRANSACTION_ID_CONFLICT');

                return;
            }
            DB::table('customer_payment_refunds')->where('id', $refund->id)->update([
                'provider_tran_id' => (string) $id, 'state' => 'submitted', 'submitted_at' => now(),
                'exception_code' => null, 'updated_at' => now(),
            ]);
        }, 3);
        // Reconciliation may already have seen this transaction while the
        // provider reply was in flight. Match persisted evidence, not amount.
        app(PaymentReconciliationService::class)->match($account, $id);
    }

    private function finishFailure(object $candidate, int $number, string $code, bool $retry): void
    {
        DB::transaction(function () use ($candidate, $number, $code, $retry): void {
            [, , $refund] = $this->locked($candidate);
            if (! $this->ownsClaim($refund, $number)) {
                return;
            }
            $again = $retry && $number < self::MAX_ATTEMPTS;
            DB::table('customer_payment_refunds')->where('id', $refund->id)->update([
                'state' => $again ? 'unknown' : 'review_required',
                'exception_code' => $retry && ! $again ? 'REFUND_RETRY_EXHAUSTED' : $code,
                'retry_at' => $again ? now()->addMinutes(2 ** $number) : null, 'updated_at' => now(),
            ]);
        }, 3);
    }

    private function ownsClaim(?object $refund, int $number): bool
    {
        return $refund !== null && $refund->state === 'executing'
            && (int) $refund->execution_attempts === $number;
    }

    private function review(string $id, string $code): void
    {
        DB::table('customer_payment_refunds')->where('id', $id)->update([
            'state' => 'review_required', 'exception_code' => $code, 'retry_at' => null, 'updated_at' => now(),
        ]);
    }

    /** Original collection evidence remains immutable; refunds have their own ledger. */
    private function eligible(?object $checkout, object $attempt, object $refund): bool
    {
        if ($checkout === null || $checkout->exception_code !== null
            || ! in_array($checkout->state, ['completed', 'unfulfilled_refund_pending'], true)
            || ($checkout->state === 'completed' && $checkout->receipt === null)
            || ($checkout->state === 'unfulfilled_refund_pending'
                && ($checkout->receipt !== null || $refund->reason !== 'paid_checkout_unfulfilled'))
            || ! $attempt->mapping_verified || $attempt->state !== 'paid'
            || $attempt->provider_tran_id === null || (int) $attempt->provider_status !== ShamCashBillStatus::Paid->value
            || $refund->provider_tran_id !== null || $refund->provider_idempotency_key !== 'refund-'.$refund->id
            || (int) $refund->currency_id !== (int) $checkout->currency_id
            || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
            return false;
        }
        $billRemaining = ShamCashAmount::minorUnits((string) $checkout->amount);
        $allocated = $billRemaining;
        $balances = [];
        foreach (DB::table('customer_payment_allocations')->where('checkout_id', $checkout->id)->lockForUpdate()->get() as $allocation) {
            $minor = ShamCashAmount::minorUnits((string) $allocation->amount);
            if ((int) $allocation->currency_id !== (int) $checkout->currency_id || $minor > $allocated) {
                return false;
            }
            if ($checkout->state === 'unfulfilled_refund_pending'
                && ($allocation->target_type !== 'unfulfilled_checkout' || $allocation->target_id !== $checkout->id)) {
                return false;
            }
            $balances[$allocation->id] = $minor;
            $allocated -= $minor;
        }
        if ($allocated !== 0) {
            return false;
        }
        foreach (DB::table('customer_payment_refunds')->where('checkout_id', $checkout->id)->lockForUpdate()->get() as $row) {
            $minor = ShamCashAmount::minorUnits(ShamCashAmount::positive((string) $row->amount));
            if ((int) $row->currency_id !== (int) $checkout->currency_id || $minor > $billRemaining
                || ! isset($balances[$row->allocation_id]) || $minor > $balances[$row->allocation_id]
                || ($row->provider_account !== null && $row->provider_account !== $attempt->provider_account)) {
                return false;
            }
            $balances[$row->allocation_id] -= $minor;
            $billRemaining -= $minor;
        }

        return true;
    }

    private function locked(object $candidate): array
    {
        return [
            DB::table('customer_payment_checkouts')->where('id', $candidate->checkout_id)->lockForUpdate()->first(),
            DB::table('customer_payment_attempts')->where('checkout_id', $candidate->checkout_id)->lockForUpdate()->first(),
            DB::table('customer_payment_refunds')->where('id', $candidate->id)->lockForUpdate()->first(),
        ];
    }
}
