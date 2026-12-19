<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final readonly class PaidCheckoutFinalizer
{
    public function __construct(private PaymentCheckoutDomains $domains) {}

    /** Synchronous finalization with the existing durable retry policy. */
    public function finalizeWithRetry(string $checkoutId): void
    {
        try {
            $this->finalize($checkoutId);
        } catch (Throwable) {
            DB::transaction(function () use ($checkoutId): void {
                $row = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->lockForUpdate()->first();
                if ($row === null || ! in_array($row->state, ['paid_pending_finalization', 'no_charge_pending_finalization'], true)
                    || ($row->finalization_retry_at !== null && now()->lt($row->finalization_retry_at))) {
                    return;
                }
                $count = (int) $row->finalization_attempts + 1;
                DB::table('customer_payment_checkouts')->where('id', $checkoutId)->update([
                    'finalization_attempts' => $count,
                    'finalization_retry_at' => now()->addMinutes(min(60, 2 ** min($count, 6))),
                    'state' => $count >= 8 ? 'requires_reconciliation' : $row->state,
                    'exception_code' => $count >= 8 ? 'FINALIZATION_RETRY_EXHAUSTED' : null,
                    'updated_at' => now(),
                ]);
            }, 3);
            Log::warning('Customer payment finalization requires recovery.', ['checkout_id' => $checkoutId]);
        }
    }

    /** Atomic existing domain receipt + allocations. No provider HTTP. */
    public function finalize(string $checkoutId): ?array
    {
        return DB::transaction(function () use ($checkoutId): ?array {
            $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->lockForUpdate()->first();
            if ($checkout === null) {
                return null;
            }
            if ($checkout->receipt !== null) {
                return $this->canonicalReceipt(json_decode($checkout->receipt, true, 32, JSON_THROW_ON_ERROR));
            }
            $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->lockForUpdate()->first();
            $expected = ShamCashAmount::minorUnits((string) $checkout->amount);
            if ($checkout->exception_code !== null
                || ($checkout->finalization_retry_at !== null && now()->lt($checkout->finalization_retry_at))
                || ($expected === 0 && ($checkout->state !== 'no_charge_pending_finalization' || $attempt !== null))
                || ($expected > 0 && ($checkout->state !== 'paid_pending_finalization'
                    || $attempt === null || ! $attempt->mapping_verified || $attempt->state !== 'paid'
                    || $attempt->provider_tran_id === null || $attempt->provider_status !== ShamCashBillStatus::Paid->value))) {
                return null;
            }
            if ($attempt !== null && DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
                return null;
            }

            $result = $this->domains->for($checkout->section)->finalize($checkout);
            $fineAllocation = app(\App\Services\Fines\CustomerFineService::class)
                ->finalize($checkout, $result['receipt']);
            if ($fineAllocation !== null) {
                $result['allocations'][] = $fineAllocation;
                $result['receipt']['customerFine'] = [
                    'id' => $fineAllocation['id'], 'amount' => $fineAllocation['amount'],
                ];
            }
            if ($result['receipt'] === [] || $result['allocations'] === []) {
                throw new LogicException('PAYMENT_FINALIZATION_RECEIPT_REQUIRED');
            }
            $remaining = $expected;
            foreach ($result['allocations'] as $allocation) {
                $amount = ShamCashAmount::normalize($allocation['amount']);
                $minor = ShamCashAmount::minorUnits($amount);
                if ($minor > $remaining || $allocation['type'] === '' || $allocation['id'] === '') {
                    throw new LogicException('PAYMENT_ALLOCATION_MISMATCH');
                }
                $remaining -= $minor;
                DB::table('customer_payment_allocations')->insert([
                    'id' => (string) Str::uuid(),
                    'checkout_id' => $checkoutId,
                    'target_type' => $allocation['type'],
                    'target_id' => $allocation['id'],
                    'restaurant_order_id' => $allocation['type'] === 'restaurant_order' ? (int) $allocation['id'] : null,
                    'supermarket_order_id' => $allocation['type'] === 'supermarket_order' ? (int) $allocation['id'] : null,
                    'cleaning_booking_id' => match ($allocation['type']) {
                        'cleaning_booking' => (int) $allocation['id'],
                        'cleaning_extension' => (int) $allocation['bookingId'],
                        default => null,
                    },
                    'amount' => $amount,
                    'currency_id' => $checkout->currency_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            if ($remaining !== 0) {
                throw new LogicException('PAYMENT_ALLOCATION_MISMATCH');
            }
            $receipt = $this->canonicalReceipt($result['receipt']);
            DB::table('customer_payment_checkouts')->where('id', $checkoutId)->update([
                'state' => 'completed',
                'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
                'active_subject' => null,
                'updated_at' => now(),
            ]);

            if ($checkout->section === 'cleaning' && isset($receipt['extensionId'])) {
                try {
                    $extension = app(\Modules\Cleaning\Services\CleaningV3LiveExtensionService::class)
                        ->applyPaidCheckout($checkoutId);
                    $receipt['extensionStatus'] = $extension['status'];
                    $receipt['priceRevision'] = $extension['nextRevision'];
                } catch (\DomainException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                    Log::warning('Paid cleaning extension requires reconciliation.', [
                        'checkout_id' => $checkoutId, 'reason' => $exception->getMessage(),
                    ]);
                }
                $receipt = $this->canonicalReceipt($receipt);
                DB::table('customer_payment_checkouts')->where('id', $checkoutId)
                    ->update(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }

            if ($checkout->section === 'cleaning' && ! isset($receipt['extensionId'])) {
                // Admission is a nested transaction: a legitimate operational
                // blocker must not erase verified payment or the created order.
                foreach ($receipt['bookings'] ?? [] as $index => $row) {
                    $booking = \Modules\Cleaning\Models\CleaningBooking::query()->findOrFail((int) $row['bookingId']);
                    $allocation = app(\Modules\Cleaning\Services\CleaningV3MaterialPreparation::class)->allocate($booking);
                    if ($allocation === 'shortage') {
                        Log::warning('Paid cleaning booking has a material stock shortage.', ['booking_id' => $booking->id]);
                    }
                    try {
                        $admission = app(\Modules\Cleaning\Services\CleaningV3OperationalApprovalService::class)
                            ->admitAutomatically((int) $row['bookingId']);
                        if ($admission['approved']) {
                            $receipt['bookings'][$index]['admissionStatus'] = 'approved';
                            if ((int) ($receipt['bookingId'] ?? 0) === (int) $row['bookingId']) {
                                $receipt['admissionStatus'] = 'approved';
                                $receipt['canDispatch'] = true;
                            }
                        }
                    } catch (\DomainException $exception) {
                        Log::warning('Paid cleaning admission requires reconciliation.', [
                            'booking_id' => $row['bookingId'], 'reason' => $exception->getMessage(),
                        ]);
                    }
                }
                $receipt = $this->canonicalReceipt($receipt);
                DB::table('customer_payment_checkouts')->where('id', $checkoutId)
                    ->update(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }

            return $receipt;
        }, 3);
    }

    /** Compensate only a verified, exhausted checkout with no delivered resource or receipt. */
    public function compensateUnfulfilled(string $checkoutId): bool
    {
        return DB::transaction(function () use ($checkoutId): bool {
            $checkout = DB::table('customer_payment_checkouts')->where('id', $checkoutId)->lockForUpdate()->first();
            if ($checkout === null || $checkout->state !== 'requires_reconciliation'
                || $checkout->exception_code !== 'FINALIZATION_RETRY_EXHAUSTED'
                || (int) $checkout->finalization_attempts < 8 || $checkout->receipt !== null
                || ! in_array($checkout->section, ['restaurant', 'supermarket', 'cleaning'], true)) {
                return false;
            }
            $domain = $this->domains->for($checkout->section);
            if (! $domain instanceof \Modules\User\Services\CommercePaymentDomain
                && ! $domain instanceof \Modules\Cleaning\Services\CleaningPaymentDomain) {
                return false;
            }
            $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->lockForUpdate()->first();
            $amount = ShamCashAmount::normalize((string) $checkout->amount);
            $table = match ($checkout->section) {
                'restaurant' => 'orders', 'supermarket' => 'sm_orders', 'cleaning' => 'cleaning_bookings',
            };
            $cleaningDelivered = $checkout->section === 'cleaning' && (
                DB::table('cleaning_booking_quotes')->where('id', $checkout->quote_id)->whereNotNull('cleaning_booking_id')->exists()
                || DB::table('cleaning_v3_live_extension_quotes')->where('id', $checkout->quote_id)
                    ->whereNotNull('applied_revision')->exists());
            if ($cleaningDelivered || DB::table($table)->where('payment_checkout_id', $checkoutId)->exists()
                || DB::table('customer_payment_allocations')->where('checkout_id', $checkoutId)->exists()
                || ($amount === '0.00' && $attempt !== null)
                || ($amount !== '0.00' && ($attempt === null || ! $attempt->mapping_verified
                    || $attempt->state !== 'paid' || $attempt->provider_tran_id === null
                    || (int) $attempt->provider_status !== ShamCashBillStatus::Paid->value
                    || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                        ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()))) {
                return false;
            }

            // The release, compensation allocation and refund reservation are one
            // transaction. Failure preserves the original holds and evidence.
            $domain->release($checkout);
            app(\App\Services\Fines\CustomerFineService::class)->release($checkout->id);
            if ($amount === '0.00') {
                DB::table('customer_payment_checkouts')->where('id', $checkoutId)->update([
                    'state' => 'unfulfilled_no_charge', 'active_subject' => null,
                    'exception_code' => null, 'updated_at' => now(),
                ]);

                return true;
            }
            $allocationId = (string) Str::uuid();
            DB::table('customer_payment_allocations')->insert([
                'id' => $allocationId, 'checkout_id' => $checkoutId,
                'target_type' => 'unfulfilled_checkout', 'target_id' => $checkoutId,
                'amount' => $amount, 'currency_id' => $checkout->currency_id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('customer_payment_checkouts')->where('id', $checkoutId)->update([
                'state' => 'unfulfilled_refund_pending', 'exception_code' => null, 'updated_at' => now(),
            ]);
            app(PaymentRefundService::class)->reserve($checkoutId, $allocationId, $amount,
                'unfulfilled-'.$checkoutId, 'paid_checkout_unfulfilled');

            // Active subject deliberately remains locked until WP-07 verifies refund.
            return true;
        }, 3);
    }

    /** MySQL stores JSON object members in its own order; list order is semantic. */
    private function canonicalReceipt(array $receipt): array
    {
        if (! array_is_list($receipt)) {
            ksort($receipt);
        }
        foreach ($receipt as $key => $value) {
            if (is_array($value)) {
                $receipt[$key] = $this->canonicalReceipt($value);
            }
        }

        return $receipt;
    }
}
