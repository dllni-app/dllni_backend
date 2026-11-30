<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Jobs\FinalizePaidCheckoutJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Durable database scan recovers any lost queue dispatch. */
final readonly class CustomerPaymentRecovery
{
    public function __construct(private CustomerPaymentService $payments) {}

    public function run(): void
    {
        if (! app()->environment('local', 'testing', 'staging')
            || config('telescope.enabled') === true || ! Schema::hasTable('customer_payment_checkouts')) {
            return;
        }

        // Do not let early callbacks waiting for the create mapping starve
        // other events. An unmatched event is retained as a quarantined case.
        $events = DB::table('customer_payment_events as e')
            ->leftJoin('customer_payment_attempts as a', function ($join): void {
                $join->on('a.bill_no', '=', 'e.bill_no')->on('a.provider_account', '=', 'e.provider_account');
            })->where('e.state', 'pending')
            ->where(fn ($query) => $query->whereNull('a.id')->orWhere('a.mapping_verified', true))
            ->orderBy('e.updated_at')->orderBy('e.id')->limit(100)->pluck('e.id');
        foreach ($events as $id) {
            try {
                $this->payments->processEvent((int) $id);
            } catch (Throwable) {
                // Move a repeatedly failing event behind older pending work.
                // Keep it durable and eligible for the next bounded scan.
                DB::table('customer_payment_events')->where('id', $id)->where('state', 'pending')->update([
                    'exception_code' => 'EVENT_PROCESSING_RETRY', 'updated_at' => now(),
                ]);
                Log::warning('Customer payment inbox event retained for recovery.', ['event_id' => $id]);
            }
        }
        if (config('shamcash.sandbox_enabled') === true) {
            $attempts = DB::table('customer_payment_attempts')->whereIn('state', ['creating', 'pending', 'unknown'])
                ->whereNull('fallback_claimed_at')->where('fallback_due_at', '<=', now())
                ->where(function ($query): void {
                    $query->where('mapping_verified', false)->orWhereNotExists(function ($events): void {
                        $events->selectRaw('1')->from('customer_payment_events')
                            ->whereColumn('customer_payment_events.provider_account', 'customer_payment_attempts.provider_account')
                            ->whereColumn('customer_payment_events.bill_no', 'customer_payment_attempts.bill_no');
                    });
                })
                ->orderBy('fallback_due_at')->limit(5)->pluck('id');
            foreach ($attempts as $id) {
                try {
                    $this->payments->fallback($id);
                } catch (Throwable) {
                    Log::warning('Customer payment fallback requires reconciliation.', ['attempt_id' => $id]);
                }
            }
        }
        $interrupted = DB::table('customer_payment_attempts as a')
            ->join('customer_payment_checkouts as c', 'c.id', '=', 'a.checkout_id')
            ->whereIn('a.state', ['creating', 'pending', 'unknown'])
            ->whereIn('c.state', ['awaiting_payment', 'payment_unknown'])
            ->whereNull('a.fallback_finished_at')
            ->whereNotNull('a.fallback_claimed_at')->where('a.fallback_claimed_at', '<=', now()->subMinutes(2))
            ->orderBy('a.fallback_claimed_at')->limit(100)->pluck('a.id');
        foreach ($interrupted as $id) {
            $this->payments->markInterruptedFallback($id);
        }
        $checkouts = DB::table('customer_payment_checkouts')->whereIn('state', ['paid_pending_finalization', 'no_charge_pending_finalization'])
            ->where(fn ($query) => $query->whereNull('finalization_retry_at')->orWhere('finalization_retry_at', '<=', now()))
            ->orderBy('updated_at')->limit(100)->pluck('id');
        foreach ($checkouts as $id) {
            try {
                FinalizePaidCheckoutJob::dispatch($id)->afterCommit();
            } catch (Throwable) {
                Log::warning('Customer payment finalizer dispatch will be recovered.', ['checkout_id' => $id]);
            }
        }
        $unfulfilled = DB::table('customer_payment_checkouts')
            ->whereIn('section', ['restaurant', 'supermarket', 'cleaning'])
            ->where('state', 'requires_reconciliation')->where('exception_code', 'FINALIZATION_RETRY_EXHAUSTED')
            ->where('finalization_attempts', '>=', 8)
            ->where(fn ($q) => $q->whereNull('finalization_retry_at')->orWhere('finalization_retry_at', '<=', now()))
            ->orderBy('updated_at')->limit(25)->pluck('id');
        foreach ($unfulfilled as $id) {
            try {
                app(PaidCheckoutFinalizer::class)->compensateUnfulfilled($id);
            } catch (Throwable) {
                // No partial compensation: retain the original evidence for reconciliation.
                Log::warning('Unfulfilled customer payment requires manual reconciliation.', ['checkout_id' => $id]);
            }
            DB::table('customer_payment_checkouts')->where('id', $id)
                ->where('state', 'requires_reconciliation')->where('exception_code', 'FINALIZATION_RETRY_EXHAUSTED')
                ->update(['finalization_retry_at' => now()->addHour(), 'updated_at' => now()]);
        }
        if (Schema::hasColumn('cleaning_v3_live_extension_quotes', 'payment_checkout_id')) {
            $extensions = DB::table('cleaning_v3_live_extension_quotes as e')
                ->join('customer_payment_checkouts as c', 'c.id', '=', 'e.payment_checkout_id')
                ->where('e.status', 'crew_approved')->whereNull('e.applied_revision')
                ->where('e.expires_at', '<=', now('UTC'))->where('c.state', 'completed')
                ->orderBy('e.expires_at')->limit(25)->pluck('c.id');
            foreach ($extensions as $id) {
                try {
                    app(\Modules\Cleaning\Services\CleaningV3LiveExtensionService::class)->compensateExpiredElectronicOffer($id);
                } catch (Throwable) {
                    Log::warning('Unapplied cleaning extension requires manual reconciliation.', ['checkout_id' => $id]);
                }
            }
        }
        // Independent release flags. No provider action while disabled.
        try {
            app(PaymentReconciliationService::class)->run();
        } catch (Throwable) {
            Log::warning('Customer payment transaction reconciliation requires review.');
        }
        try {
            app(PaymentRefundExecutor::class)->run();
        } catch (Throwable) {
            Log::warning('Customer refund execution requires review.');
        }
    }
}
