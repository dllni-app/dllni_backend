<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final readonly class CustomerPaymentService
{
    public function __construct(
        private PaymentCheckoutDomains $domains,
        private ShamCashClient $client,
    ) {}

    public function initiate(int $userId, string $section, string $quoteId, string $key, ?string $fineToken = null): array
    {
        if (config('shamcash.checkout_enabled') !== true
            || ! app()->environment('local', 'testing', 'staging')
            || config('telescope.enabled') === true) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }
        if (! Str::isUuid($quoteId) || preg_match('/\A[A-Za-z0-9_-]{16,80}\z/D', $key) !== 1
            || ! in_array($section, ['restaurant', 'supermarket', 'cleaning'], true)) {
            throw new InvalidArgumentException('INVALID_PAYMENT_IDENTITY');
        }

        // Serialize every initiation for the owner (including a changed quote or
        // idempotency key). Domain adapters must use the same lock order.
        [$checkoutId, $attemptId] = DB::transaction(function () use ($userId, $section, $quoteId, $key, $fineToken): array {
            $owner = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if ($owner === null || $owner->module_type !== null) {
                throw new HttpException(403, 'PAYMENT_CUSTOMER_REQUIRED');
            }
            $existing = DB::table('customer_payment_checkouts')->where('user_id', $userId)
                ->where('section', $section)->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->quote_id !== $quoteId) {
                    throw new ConflictHttpException('PAYMENT_IDEMPOTENCY_CONFLICT');
                }

                return [$existing->id, null]; // Never send createBill again.
            }
            if (DB::table('customer_payment_checkouts')->where('user_id', $userId)
                ->where('section', $section)->where('quote_id', $quoteId)->exists()) {
                throw new ConflictHttpException('PAYMENT_QUOTE_ALREADY_USED');
            }

            $checkoutId = (string) Str::uuid();
            $prepared = $this->domains->for($section)->prepare($userId, $quoteId, $checkoutId);
            $fineAmount = app(\App\Services\Fines\CustomerFineService::class)
                ->reserve($userId, $section, $quoteId, $checkoutId, $prepared['purpose'] === 'initial', $fineToken);
            $amount = bcadd(ShamCashAmount::normalize($prepared['amount']), $fineAmount, 2);
            $subject = $prepared['subject'];
            if (! is_string($subject) || $subject === '' || mb_strlen($subject) > 128
                || ! in_array($prepared['purpose'], ['initial', 'delta'], true)
                || ($prepared['purpose'] === 'delta' && $section !== 'cleaning')
                || preg_match('/\A[a-f0-9]{64}\z/D', $prepared['fingerprint']) !== 1
                || ! in_array($prepared['currencyId'], [1, 2], true)) {
                throw new InvalidArgumentException('INVALID_DOMAIN_PAYMENT_QUOTE');
            }
            $activeSubject = hash('sha256', $userId.':'.$section.':'.$subject);
            if (DB::table('customer_payment_checkouts')->where('active_subject', $activeSubject)->exists()) {
                throw new ConflictHttpException('PAYMENT_ALREADY_PENDING');
            }

            $account = $amount === '0.00' ? null : ShamCashAccount::sandbox();
            DB::table('customer_payment_checkouts')->insert([
                'id' => $checkoutId,
                'user_id' => $userId,
                'section' => $section,
                'purpose' => $prepared['purpose'],
                'quote_id' => $quoteId,
                'idempotency_key' => $key,
                'active_subject' => $activeSubject,
                'subject' => $subject,
                'quote_fingerprint' => $prepared['fingerprint'],
                'amount' => $amount,
                'currency_id' => $prepared['currencyId'],
                'state' => $account === null ? 'no_charge_pending_finalization' : 'awaiting_payment',
                'reservation_reference' => json_encode($prepared['reservation'], JSON_THROW_ON_ERROR),
                'held_restaurant_cart_id' => $section === 'restaurant' ? ($prepared['reservation']['cartId'] ?? null) : null,
                'held_supermarket_cart_id' => $section === 'supermarket' ? ($prepared['reservation']['cartId'] ?? null) : null,
                'protected_restaurant_id' => $section === 'restaurant' ? ($prepared['reservation']['merchantId'] ?? null) : null,
                'protected_supermarket_store_id' => $section === 'supermarket' ? ($prepared['reservation']['merchantId'] ?? null) : null,
                'cleaning_quote_id' => $section === 'cleaning' && ! isset($prepared['reservation']['extensionId']) ? $quoteId : null,
                'cleaning_extension_id' => $section === 'cleaning' ? ($prepared['reservation']['extensionId'] ?? null) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (in_array($section, ['restaurant', 'supermarket'], true) && isset($prepared['reservation']['cartId'])) {
                app(\Modules\User\Services\CommercePaymentResourceProtection::class)->protectCart($checkoutId, $section, $prepared['reservation']);
            }
            if ($account === null) {
                return [$checkoutId, null];
            }
            $attemptId = (string) Str::uuid();
            DB::table('customer_payment_attempts')->insert([
                'id' => $attemptId,
                'checkout_id' => $checkoutId,
                'provider_account' => $account,
                'bill_no' => 'dllni-'.$attemptId,
                'state' => 'creating',
                'payment_expires_at' => now()->addMinutes(10),
                'fallback_due_at' => now()->addMinutes(10),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$checkoutId, $attemptId];
        }, 3);

        if ($attemptId !== null) {
            // Also respect an outer caller-owned transaction, if present.
            // A rolled-back outer transaction must never issue a bill.
            if (DB::transactionLevel() > 0) {
                DB::afterCommit(fn () => $this->createBill($checkoutId, $attemptId));
            } else {
                $this->createBill($checkoutId, $attemptId);
            }
        }

        // No-charge checkouts and duplicate initiation responses also converge
        // without waiting for a worker.
        $this->resumeCheckout($checkoutId);

        return $this->status($userId, $checkoutId);
    }

    /** Owner-only recovery from persisted evidence; no provider polling. */
    public function refreshedStatus(int $userId, string $checkoutId): array
    {
        $status = $this->status($userId, $checkoutId);
        if (in_array($status['state'], ['awaiting_payment', 'payment_unknown', 'paid_pending_finalization', 'no_charge_pending_finalization'], true)) {
            $this->resumeCheckout($checkoutId);

            return $this->status($userId, $checkoutId);
        }

        return $status;
    }

    /** Own DB only; never poll provider from a customer's status request. */
    public function status(int $userId, string $checkoutId): array
    {
        if (config('telescope.enabled') === true) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }
        $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)
            ->where('user_id', $userId)->first();
        if ($checkout === null) {
            throw new NotFoundHttpException('PAYMENT_NOT_FOUND');
        }
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->first();
        $url = null;
        if ($checkout->state === 'awaiting_payment' && $attempt?->state === 'pending'
            && $attempt->payment_url !== null && now()->lt($attempt->payment_expires_at)) {
            try {
                $this->assertAccount($attempt);
                $url = $this->client->validatePaymentUrl(Crypt::decryptString($attempt->payment_url));
            } catch (Throwable) {
                // Changed credentials/host or invalid encrypted data must not
                // expose a stale link; the original bill remains recoverable.
            }
        }
        $reserved = 0;
        $refunded = 0;
        foreach (DB::table('customer_payment_refunds')->where('checkout_id', $checkoutId)->get(['amount', 'state']) as $refund) {
            $minor = ShamCashAmount::minorUnits((string) $refund->amount);
            if ($refund->state === 'confirmed') {
                $refunded += $minor;
            } else {
                $reserved += $minor;
            }
        }
        $amount = ShamCashAmount::minorUnits((string) $checkout->amount);

        return [
            'checkoutId' => $checkout->id,
            'quoteId' => $checkout->quote_id,
            'attemptId' => $attempt?->id,
            'section' => $checkout->section,
            'purpose' => $checkout->purpose,
            'state' => $checkout->state,
            'amount' => ShamCashAmount::normalize((string) $checkout->amount),
            'fineAmount' => ShamCashAmount::normalize((string) (DB::table('customer_fine_quotes')
                ->where('checkout_id', $checkout->id)->where('decision', 'pay')->value('amount') ?? '0.00')),
            'currencyId' => (int) $checkout->currency_id,
            'paymentUrl' => $url,
            'expiresAt' => $attempt === null ? null : \Illuminate\Support\Carbon::parse($attempt->payment_expires_at)->toIso8601String(),
            'receipt' => $checkout->receipt === null ? null : json_decode($checkout->receipt, true, 32, JSON_THROW_ON_ERROR),
            'refundState' => $reserved > 0 ? 'refund_pending' : ($refunded === 0 ? 'none' : ($refunded === $amount ? 'refunded' : 'partially_refunded')),
            'refundPendingAmount' => ShamCashAmount::fromMinorUnits($reserved),
            'refundedAmount' => ShamCashAmount::fromMinorUnits($refunded),
            'exceptionCode' => $checkout->exception_code,
        ];
    }

    public function pending(int $userId): array
    {
        return DB::table('customer_payment_checkouts')->where('user_id', $userId)
            ->where(function ($q): void {
                $q->whereNotIn('state', ['completed', 'expired_unpaid', 'cancelled_unpaid', 'refunded', 'unfulfilled_no_charge'])
                    ->orWhere(function ($q): void {
                        $q->where('state', 'completed')->where(function ($q): void {
                            $q->whereNotNull('exception_code')->orWhereExists(function ($q): void {
                                $q->selectRaw('1')->from('customer_payment_refunds')
                                    ->whereColumn('customer_payment_refunds.checkout_id', 'customer_payment_checkouts.id')
                                    ->where('state', '!=', 'confirmed');
                            });
                        });
                    });
            })
            ->orderByDesc('created_at')->limit(100)->pluck('id')
            ->map(fn (string $id): array => $this->status($userId, $id))->all();
    }

    /** Rollout policy, not a promise of provider availability or a payment grant. */
    public function capabilities(): array
    {
        $enabled = config('shamcash.checkout_enabled') === true
            && app()->environment('local', 'testing', 'staging')
            && config('telescope.enabled') !== true;
        $commerce = config('shamcash.commerce_required') === true;
        $cleaning = config('shamcash.cleaning_required') === true;

        return [
            'restaurant' => ['required' => $commerce, 'canInitiate' => $enabled && $commerce],
            'supermarket' => ['required' => $commerce, 'canInitiate' => $enabled && $commerce],
            'cleaning' => ['required' => $cleaning, 'canInitiate' => $enabled && $cleaning
                && config('cleaning_v3_catalog.new_booking_admission_enabled', false)
                && config('cleaning_v3_catalog.admin_publication_enabled', false)],
        ];
    }

    /**
     * Cancel an unpaid Sham Cash checkout ONLY before the customer confirms
     * payment on Sham Cash. Verifies live provider status via getBillInfo first
     * so a paid bill is never abandoned or double-booked.
     */
    public function cancelUnpaid(int $userId, string $checkoutId): array
    {
        if (config('telescope.enabled') === true) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }

        $target = DB::transaction(function () use ($userId, $checkoutId): array {
            [$checkout, $attempt] = $this->locked($checkoutId);
            if ($checkout === null || (int) $checkout->user_id !== $userId) {
                throw new NotFoundHttpException('PAYMENT_NOT_FOUND');
            }
            if (in_array($checkout->state, ['cancelled_unpaid', 'expired_unpaid'], true)) {
                return ['alreadyTerminal' => true, 'checkout' => $checkout, 'attempt' => $attempt];
            }
            if ($checkout->state !== 'awaiting_payment') {
                throw new ConflictHttpException('PAYMENT_ALREADY_CONFIRMED');
            }
            if ($attempt === null || ! $attempt->mapping_verified || $attempt->state !== 'pending') {
                throw new ConflictHttpException('PAYMENT_CANNOT_CANCEL_STATE');
            }
            if (DB::table('customer_payment_events')
                ->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)
                ->where('status_id', ShamCashBillStatus::Paid->value)
                ->where('state', 'pending')
                ->exists()) {
                throw new ConflictHttpException('PAYMENT_ALREADY_CONFIRMED');
            }

            return ['alreadyTerminal' => false, 'checkout' => $checkout, 'attempt' => $attempt];
        }, 3);

        if ($target['alreadyTerminal']) {
            return $this->status($userId, $checkoutId);
        }

        $checkout = $target['checkout'];
        $attempt = $target['attempt'];

        try {
            $this->assertAccount($attempt);
            $response = $this->client->getBillInfo($attempt->bill_no);
            $evidence = ShamCashBillEvidence::fromResponse($response, $attempt, $checkout, $this->client, false);
        } catch (Throwable) {
            throw new HttpException(503, 'PAYMENT_STATUS_UNVERIFIED');
        }

        if ($evidence->status === ShamCashBillStatus::Paid) {
            DB::transaction(function () use ($checkoutId, $evidence): void {
                [$current, $currentAttempt] = $this->locked($checkoutId);
                if ($current !== null && $currentAttempt !== null) {
                    $this->applyTerminal($current, $currentAttempt, ShamCashBillStatus::Paid, $evidence->transactionId);
                }
            }, 3);
            $this->resumeCheckout($checkoutId);
            throw new ConflictHttpException('PAYMENT_ALREADY_CONFIRMED');
        }

        if (in_array($evidence->status, [ShamCashBillStatus::Refunded, ShamCashBillStatus::PartiallyRefunded], true)) {
            DB::transaction(function () use ($checkoutId, $evidence): void {
                [$current, $currentAttempt] = $this->locked($checkoutId);
                if ($current !== null && $currentAttempt !== null) {
                    DB::table('customer_payment_attempts')->where('id', $currentAttempt->id)->update([
                        'state' => $evidence->status === ShamCashBillStatus::Refunded ? 'refunded' : 'partially_refunded',
                        'provider_status' => $evidence->status->value,
                        'payment_url' => null,
                        'updated_at' => now(),
                    ]);
                    $this->exception($current, 'REFUND_EVIDENCE_REQUIRES_RECONCILIATION');
                }
            }, 3);
            throw new ConflictHttpException('PAYMENT_ALREADY_CONFIRMED');
        }

        if ($evidence->status === ShamCashBillStatus::Expired) {
            DB::transaction(function () use ($checkoutId): void {
                [$current, $currentAttempt] = $this->locked($checkoutId);
                if ($current !== null && $currentAttempt !== null && ! in_array($current->state, ['expired_unpaid', 'cancelled_unpaid'], true)) {
                    $this->applyTerminal($current, $currentAttempt, ShamCashBillStatus::Expired, null);
                }
            }, 3);

            return $this->status($userId, $checkoutId);
        }

        DB::transaction(function () use ($userId, $checkoutId): void {
            [$current, $currentAttempt] = $this->locked($checkoutId);
            if ($current === null || (int) $current->user_id !== $userId) {
                throw new NotFoundHttpException('PAYMENT_NOT_FOUND');
            }
            if (in_array($current->state, ['cancelled_unpaid', 'expired_unpaid'], true)) {
                return;
            }
            if ($current->state !== 'awaiting_payment' || $currentAttempt === null || $currentAttempt->state !== 'pending') {
                throw new ConflictHttpException('PAYMENT_ALREADY_CONFIRMED');
            }
            if (DB::table('customer_payment_events')
                ->where('provider_account', $currentAttempt->provider_account)
                ->where('bill_no', $currentAttempt->bill_no)
                ->where('status_id', ShamCashBillStatus::Paid->value)
                ->where('state', 'pending')
                ->lockForUpdate()
                ->exists()) {
                throw new ConflictHttpException('PAYMENT_ALREADY_CONFIRMED');
            }

            $this->domains->for($current->section)->release($current);
            app(\App\Services\Fines\CustomerFineService::class)->release($current->id);
            DB::table('customer_payment_attempts')->where('id', $currentAttempt->id)->update([
                'state' => 'cancelled',
                'payment_url' => null,
                'updated_at' => now(),
            ]);
            DB::table('customer_payment_checkouts')->where('id', $current->id)->update([
                'state' => 'cancelled_unpaid',
                'active_subject' => null,
                'exception_code' => null,
                'updated_at' => now(),
            ]);
        }, 3);

        return $this->status($userId, $checkoutId);
    }

    /** Recover a lost initiation response, including terminal receipts, without another bill. */
    public function forQuote(int $userId, string $section, string $quoteId): ?array
    {
        if (config('telescope.enabled') === true) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }
        $checkoutId = DB::table('customer_payment_checkouts')
            ->where('user_id', $userId)->where('section', $section)
            ->where('quote_id', $quoteId)->value('id');

        return $checkoutId === null ? null : $this->status($userId, $checkoutId);
    }

    /** Persist first, then resolve the authenticated bill inline. No queue or provider HTTP. */
    public function receiveEvent(ShamCashProviderEvent $event, string $account): void
    {
        $id = $this->acceptEvent($event, $account);
        $checkoutId = DB::table('customer_payment_attempts')->where('bill_no', $event->billNo)
            ->where('provider_account', $account)->value('checkout_id');
        if ($checkoutId === null) {
            $this->processEvent($id);

            return;
        }
        $this->resumeCheckout($checkoutId);
    }

    /** Process persisted evidence for this bill before attempting domain finalization. */
    private function resumeCheckout(string $checkoutId): void
    {
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->first();
        if ($attempt !== null && $attempt->mapping_verified) {
            $events = DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->orderBy('id')->pluck('id');
            foreach ($events as $id) {
                try {
                    $this->processEvent((int) $id);
                } catch (Throwable) {
                    // Preserve the inbox entry for retry; a pending event blocks finalization.
                    Log::warning('Customer payment inbox event retained for recovery.', ['event_id' => $id]);

                    return;
                }
            }
        }
        if (DB::table('customer_payment_checkouts')->where('id', $checkoutId)
            ->whereIn('state', ['paid_pending_finalization', 'no_charge_pending_finalization'])->exists()) {
            app(PaidCheckoutFinalizer::class)->finalizeWithRetry($checkoutId);
        }
    }

    public function acceptEvent(ShamCashProviderEvent $event, string $account): int
    {
        $identity = hash('sha256', $account.':'.$event->billNo.':'.$event->status->value.':'.($event->transactionId ?? 'expired'));
        // Persist the authenticated inbox event before processing; duplicate notifications reuse it.
        DB::table('customer_payment_events')->insertOrIgnore([
            'event_key' => $identity,
            'provider_account' => $account,
            'bill_no' => $event->billNo,
            'status_id' => $event->status->value,
            'provider_tran_id' => $event->transactionId,
            'state' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id = DB::table('customer_payment_events')->where('event_key', $identity)->value('id');
        if ($id === null) {
            throw new RuntimeException('PAYMENT_EVENT_NOT_PERSISTED');
        }

        return (int) $id;
    }

    public function processEvent(int $eventId): void
    {
        $event = DB::table('customer_payment_events')->where('id', $eventId)->first();
        if ($event === null || $event->state !== 'pending') {
            return;
        }
        $candidate = DB::table('customer_payment_attempts')->where('bill_no', $event->bill_no)
            ->where('provider_account', $event->provider_account)->first();
        if ($candidate === null) {
            DB::table('customer_payment_events')->where('id', $eventId)->where('state', 'pending')
                ->update(['state' => 'quarantined', 'exception_code' => 'UNKNOWN_BILL', 'updated_at' => now()]);

            return;
        }
        DB::transaction(function () use ($candidate, $eventId): void {
            [$checkout, $attempt] = $this->locked($candidate->checkout_id);
            $event = DB::table('customer_payment_events')->where('id', $eventId)->lockForUpdate()->first();
            if ($event->state !== 'pending' || ! $attempt->mapping_verified) {
                return; // Callback may precede or outlive an ambiguous create response.
            }
            $accepted = $this->applyTerminal($checkout, $attempt, ShamCashBillStatus::from((int) $event->status_id), $event->provider_tran_id);
            DB::table('customer_payment_events')->where('id', $eventId)->update([
                'state' => $accepted ? 'processed' : 'quarantined',
                'exception_code' => $accepted ? null : 'CONTRADICTORY_PAYMENT_EVIDENCE',
                'updated_at' => now(),
            ]);
        }, 3);
    }

    /** One durable fallback claim; an interrupted call becomes a reconciliation case. */
    public function fallback(string $attemptId): void
    {
        $candidate = DB::table('customer_payment_attempts')->where('id', $attemptId)->first();
        if ($candidate === null) {
            return;
        }
        $claim = DB::transaction(function () use ($candidate): ?array {
            [$checkout, $attempt] = $this->locked($candidate->checkout_id);
            if ($attempt->fallback_claimed_at !== null || now()->lt($attempt->fallback_due_at)
                || ! in_array($attempt->state, ['creating', 'pending', 'unknown'], true)) {
                return null;
            }
            if ($attempt->mapping_verified && DB::table('customer_payment_events')
                ->where('provider_account', $attempt->provider_account)->where('bill_no', $attempt->bill_no)->exists()) {
                return null; // A verified mapping plus a received terminal event needs local recovery, not polling.
            }
            DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                'fallback_claimed_at' => now(), 'updated_at' => now(),
            ]);

            return [$checkout, $attempt];
        }, 3);
        if ($claim === null) {
            return;
        }
        [$checkout, $attempt] = $claim;
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->executeFallback($checkout, $attempt));

            return;
        }
        $this->executeFallback($checkout, $attempt);
    }

    /** A worker may die after claiming its one allowed provider fallback. */
    public function markInterruptedFallback(string $attemptId): void
    {
        $candidate = DB::table('customer_payment_attempts')->where('id', $attemptId)->first();
        if ($candidate === null) {
            return;
        }
        DB::transaction(function () use ($candidate): void {
            [$checkout, $attempt] = $this->locked($candidate->checkout_id);
            if ($attempt->fallback_claimed_at === null || $attempt->fallback_finished_at !== null
                || now()->subMinutes(2)->lt($attempt->fallback_claimed_at)
                || ! in_array($attempt->state, ['creating', 'pending', 'unknown'], true)
                || $checkout->state === 'requires_reconciliation'
                || ! in_array($checkout->exception_code, [null, 'CREATE_OUTCOME_UNKNOWN', 'FALLBACK_OUTCOME_UNKNOWN'], true)) {
                return;
            }
            DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                'state' => 'unknown', 'payment_url' => null, 'updated_at' => now(),
            ]);
            $this->checkoutState($checkout->id, 'requires_reconciliation', 'FALLBACK_INTERRUPTED');
        }, 3);
    }

    private function createBill(string $checkoutId, string $attemptId): void
    {
        $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->first();
        $attempt = DB::table('customer_payment_attempts')->where('id', $attemptId)->first();
        try {
            $this->assertAccount($attempt);
            $response = $this->client->createBill($attempt->bill_no, ShamCashAmount::positive((string) $checkout->amount), (int) $checkout->currency_id);
            $evidence = ShamCashBillEvidence::fromResponse($response, $attempt, $checkout, $this->client, true);
        } catch (Throwable) {
            // Includes transport, 1704 and malformed/mismatched replies. Preserve
            // original bill and do not release or reissue before reconciliation.
            $this->unknown($checkoutId, 'CREATE_OUTCOME_UNKNOWN');

            return;
        }
        DB::transaction(function () use ($checkoutId, $evidence): void {
            [$checkout, $attempt] = $this->locked($checkoutId);
            if ($attempt->state !== 'creating' && $attempt->state !== 'unknown') {
                return; // A concurrent authoritative recovery already resolved it.
            }
            if ($checkout->exception_code !== null && ! in_array($checkout->exception_code, ['CREATE_OUTCOME_UNKNOWN', 'FALLBACK_OUTCOME_UNKNOWN', 'BILL_STILL_PENDING'], true)) {
                return;
            }
            DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                'mapping_verified' => true,
                'state' => 'pending',
                'provider_status' => ShamCashBillStatus::Pending->value,
                'payment_url' => Crypt::encryptString($evidence->paymentUrl),
                // Ten minutes from receipt is conservative if creation was slow.
                'fallback_due_at' => now()->addMinutes(10),
                'updated_at' => now(),
            ]);
            $this->checkoutState($checkout->id, 'awaiting_payment');
        }, 3);
        // A paid callback may have arrived before createBill returned its verified mapping.
        $this->resumeCheckout($checkoutId);
    }

    private function executeFallback(object $checkout, object $attempt): void
    {
        try {
            $this->assertAccount($attempt);
            $response = $this->client->getBillInfo($attempt->bill_no);
            $evidence = ShamCashBillEvidence::fromResponse($response, $attempt, $checkout, $this->client, false);
        } catch (Throwable) {
            $this->unknown($checkout->id, 'FALLBACK_OUTCOME_UNKNOWN');

            return;
        }
        DB::transaction(function () use ($checkout, $evidence): void {
            [$current, $attempt] = $this->locked($checkout->id);
            DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                'mapping_verified' => true, 'fallback_finished_at' => now(), 'updated_at' => now(),
            ]);
            if ($evidence->status === ShamCashBillStatus::Pending) {
                if (in_array($attempt->state, ['creating', 'pending', 'unknown'], true)) {
                    DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                        'state' => 'unknown', 'payment_url' => null, 'updated_at' => now(),
                    ]);
                    $this->checkoutState($current->id, 'requires_reconciliation', 'BILL_STILL_PENDING');
                }

                return;
            }
            if (in_array($evidence->status, [ShamCashBillStatus::Refunded, ShamCashBillStatus::PartiallyRefunded], true)) {
                $transaction = $evidence->transactionId;
                $conflict = ($attempt->provider_tran_id !== null && $attempt->provider_tran_id !== $transaction)
                    || DB::table('customer_payment_attempts')->where('provider_account', $attempt->provider_account)
                        ->where('provider_tran_id', $transaction)->where('id', '!=', $attempt->id)->exists();
                DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                    'state' => $evidence->status === ShamCashBillStatus::Refunded ? 'refunded' : 'partially_refunded',
                    'provider_status' => $evidence->status->value,
                    'provider_tran_id' => $conflict ? $attempt->provider_tran_id : $transaction,
                    'payment_url' => null,
                    'updated_at' => now(),
                ]);
                $this->exception($current, 'REFUND_EVIDENCE_REQUIRES_RECONCILIATION');

                return;
            }
            $this->applyTerminal($current, $attempt, $evidence->status, $evidence->transactionId);
        }, 3);
    }

    private function applyTerminal(object $checkout, object $attempt, ShamCashBillStatus $status, ?string $transaction): bool
    {
        if (in_array($attempt->state, ['refunded', 'partially_refunded'], true)) {
            $this->exception($checkout, 'REFUND_EVIDENCE_REQUIRES_RECONCILIATION');

            return false;
        }
        if ($status === ShamCashBillStatus::Paid) {
            if ($attempt->state === 'paid' && $attempt->provider_tran_id === $transaction) {
                return true;
            }
            if ($transaction === null
                || ($attempt->provider_tran_id !== null && $attempt->provider_tran_id !== $transaction)
                || DB::table('customer_payment_attempts')->where('provider_account', $attempt->provider_account)
                    ->where('provider_tran_id', $transaction)->where('id', '!=', $attempt->id)->exists()
                || DB::table('customer_payment_refunds')->where('provider_account', $attempt->provider_account)
                    ->where('provider_tran_id', $transaction)->exists()
                || DB::table('customer_payment_provider_transactions')->where('provider_account', $attempt->provider_account)
                    ->where('tran_id', $transaction)->where(function ($q) use ($attempt, $checkout): void {
                        $q->where('bill_no', '!=', $attempt->bill_no)->orWhere('tran_type_id', '!=', 1)
                            ->orWhere('currency_id', '!=', $checkout->currency_id)->orWhere('amount', '!=', $checkout->amount)
                            ->orWhere('state', 'conflict');
                    })->exists()) {
                $this->exception($checkout, 'CONTRADICTORY_PAYMENT_EVIDENCE');

                return false;
            }
            DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                'state' => 'paid', 'provider_status' => $status->value, 'provider_tran_id' => $transaction,
                'paid_at' => now(), 'payment_url' => null, 'updated_at' => now(),
            ]);
            if (in_array($attempt->state, ['expired', 'cancelled'], true)) {
                // Expiry or pre-confirmation cancellation already released the domain resources.
                // Retain the verified collection reference for reconciliation.
                $this->exception($checkout, 'CONTRADICTORY_PAYMENT_EVIDENCE');

                return false;
            }
            // An earlier exception is not silently cleared by a paid event.
            if ($checkout->exception_code === null || in_array($checkout->exception_code, ['CREATE_OUTCOME_UNKNOWN', 'FALLBACK_OUTCOME_UNKNOWN', 'BILL_STILL_PENDING', 'FALLBACK_INTERRUPTED'], true)) {
                $this->checkoutState($checkout->id, 'paid_pending_finalization');
            }

            return true;
        }
        if ($status !== ShamCashBillStatus::Expired || $attempt->state === 'paid') {
            $this->exception($checkout, 'CONTRADICTORY_PAYMENT_EVIDENCE');

            return false;
        }
        if (in_array($attempt->state, ['expired', 'cancelled'], true)) {
            return true;
        }
        if (DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
            ->where('bill_no', $attempt->bill_no)->where('status_id', ShamCashBillStatus::Paid->value)
            ->where('state', 'pending')->lockForUpdate()->first() !== null) {
            $this->exception($checkout, 'CONTRADICTORY_PAYMENT_EVIDENCE');

            return false;
        }
        if ($checkout->exception_code !== null && ! in_array($checkout->exception_code, ['CREATE_OUTCOME_UNKNOWN', 'FALLBACK_OUTCOME_UNKNOWN', 'BILL_STILL_PENDING', 'FALLBACK_INTERRUPTED'], true)) {
            return false;
        }
        $this->domains->for($checkout->section)->release($checkout);
        app(\App\Services\Fines\CustomerFineService::class)->release($checkout->id);
        DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
            'state' => 'expired', 'provider_status' => $status->value, 'payment_url' => null, 'updated_at' => now(),
        ]);
        DB::table('customer_payment_checkouts')->where('id', $checkout->id)->update([
            'state' => 'expired_unpaid', 'active_subject' => null, 'exception_code' => null, 'updated_at' => now(),
        ]);

        return true;
    }

    private function unknown(string $checkoutId, string $code): void
    {
        DB::transaction(function () use ($checkoutId, $code): void {
            [$checkout, $attempt] = $this->locked($checkoutId);
            if ($code === 'FALLBACK_OUTCOME_UNKNOWN') {
                DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                    'fallback_finished_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (in_array($attempt->state, ['creating', 'pending', 'unknown'], true)
                && ($checkout->exception_code === null || in_array($checkout->exception_code, ['CREATE_OUTCOME_UNKNOWN', 'FALLBACK_OUTCOME_UNKNOWN', 'BILL_STILL_PENDING'], true))) {
                DB::table('customer_payment_attempts')->where('id', $attempt->id)->update([
                    'state' => 'unknown', 'payment_url' => null, 'updated_at' => now(),
                ]);
                $this->checkoutState($checkout->id, 'payment_unknown', $code);
            }
        }, 3);
    }

    private function assertAccount(object $attempt): void
    {
        if (! hash_equals($attempt->provider_account, ShamCashAccount::sandbox())) {
            throw new RuntimeException('PAYMENT_PROVIDER_ACCOUNT_CHANGED');
        }
    }

    private function exception(object $checkout, string $code): void
    {
        $this->checkoutState($checkout->id, $checkout->receipt === null ? 'requires_reconciliation' : 'completed', $code);
    }

    private function checkoutState(string $id, string $state, ?string $exception = null): void
    {
        DB::table('customer_payment_checkouts')->where('id', $id)->update([
            'state' => $state, 'exception_code' => $exception, 'updated_at' => now(),
        ]);
    }

    /** Always checkout -> attempt -> inbox/domain rows. */
    private function locked(string $id): array
    {
        $checkout = DB::table('customer_payment_checkouts')->where('id', $id)->lockForUpdate()->first();
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $id)->lockForUpdate()->first();

        return [$checkout, $attempt];
    }
}
