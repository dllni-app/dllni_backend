<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Services\Payments\PaymentRefundService;
use App\Services\Payments\ShamCashAmount;
use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Collection evidence and refund reservations, never worker settlement. */
final class CleaningCustomerPayment
{
    /** The calling domain must authorize its exact change before opening this scoped DB guard. */
    public static function beginWritePhase(string $checkoutId, string $phase): void
    {
        if (DB::transactionLevel() === 0 || ! in_array($phase, ['finalizing', 'releasing', 'cancelling', 'extending'], true)
            || DB::table('customer_payment_checkouts')->where('id', $checkoutId)->where('section', 'cleaning')
                ->whereNull('cleaning_write_phase')->update(['cleaning_write_phase' => $phase]) !== 1) {
            throw new DomainException('PAYMENT_CLEANING_WRITE_PHASE_REQUIRED');
        }
    }

    public static function endWritePhase(string $checkoutId): void
    {
        DB::table('customer_payment_checkouts')->where('id', $checkoutId)->where('section', 'cleaning')
            ->update(['cleaning_write_phase' => null]);
    }

    public static function assertNotCash(CleaningBooking $booking): void
    {
        if ($booking->payment_checkout_id !== null) {
            throw new DomainException('PAYMENT_CLEANING_CASH_COLLECTION_FORBIDDEN');
        }
    }

    public function assertCollected(CleaningBooking $booking): array
    {
        $evidence = $this->evidence($booking);
        if ($evidence['remaining'] !== ShamCashAmount::normalize((string) $booking->getRawOriginal('total_price'))) {
            throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
        }

        return $evidence;
    }

    /** Verify original collection and every accepted delta independently. */
    public function evidence(CleaningBooking $booking): array
    {
        if ($booking->payment_checkout_id === null || DB::transactionLevel() === 0) {
            throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
        }
        $allocations = DB::table('customer_payment_allocations')->where('cleaning_booking_id', $booking->id)
            ->orderBy('checkout_id')->orderBy('id')->get();
        $initial = false;
        $current = false;
        $gross = $reserved = $refunded = 0;
        $rows = [];
        foreach ($allocations as $allocation) {
            if ($allocation->target_type === 'cleaning_extension') {
                $extension = DB::table('cleaning_v3_live_extension_quotes')->where('id', $allocation->target_id)
                    ->where('payment_checkout_id', $allocation->checkout_id)->first();
                if ($extension === null || ! $booking->sessions()->whereKey($extension->cleaning_booking_session_id)->exists()) {
                    throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
                }
                // A paid but unapplied extension is not payment for the
                // current execution price. It must be applied or reconciled.
                if ($extension->status !== 'applied') {
                    continue;
                }
            } elseif ($allocation->target_type !== 'cleaning_booking' || $allocation->target_id !== (string) $booking->id) {
                throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
            }
            $checkout = DB::table('customer_payment_checkouts')->where('id', $allocation->checkout_id)->first();
            $this->assertCheckoutEvidence($checkout, $booking, $allocation);
            $initial = $initial || ($checkout->id === $booking->payment_checkout_id && $checkout->purpose === 'initial');
            $current = $current || ($allocation->target_type === 'cleaning_booking'
                && $checkout->quote_id === data_get($booking->property_details, 'v3_current_quote_id'));
            $minor = ShamCashAmount::minorUnits((string) $allocation->amount);
            $used = 0;
            foreach (DB::table('customer_payment_refunds')->where('allocation_id', $allocation->id)->get() as $refund) {
                $value = ShamCashAmount::minorUnits((string) $refund->amount);
                $used += $value;
                if ($refund->state === 'confirmed') {
                    $refunded += $value;
                }
            }
            if ($used > $minor) {
                throw new DomainException('PAYMENT_CLEANING_REFUND_REVIEW_REQUIRED');
            }
            $gross += $minor;
            $reserved += $used;
            $rows[] = ['allocation' => $allocation, 'remaining' => $minor - $used];
        }
        if (! $initial || ! $current) {
            throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
        }

        return ['allocations' => $rows, 'gross' => ShamCashAmount::fromMinorUnits($gross),
            'reserved' => ShamCashAmount::fromMinorUnits($reserved), 'refunded' => ShamCashAmount::fromMinorUnits($refunded),
            'remaining' => ShamCashAmount::fromMinorUnits($gross - $reserved)];
    }

    public function assertCheckoutEvidence(?object $checkout, CleaningBooking $booking, object $allocation): void
    {
        if ($checkout === null || $checkout->section !== 'cleaning' || $checkout->state !== 'completed'
            || $checkout->exception_code !== null || (int) $checkout->user_id !== (int) $booking->customer_id
            || $allocation->checkout_id !== $checkout->id || (int) $allocation->currency_id !== (int) $checkout->currency_id
            || (int) $allocation->cleaning_booking_id !== (int) $booking->id
            || ShamCashAmount::minorUnits((string) $allocation->amount) > ShamCashAmount::minorUnits((string) $checkout->amount)) {
            throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
        }
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkout->id)->first();
        if (ShamCashAmount::minorUnits((string) $checkout->amount) === 0) {
            if ($attempt !== null || $checkout->purpose !== 'delta') {
                throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
            }

            return;
        }
        if ($attempt === null || ! $attempt->mapping_verified || $attempt->provider_tran_id === null
            || $attempt->state !== 'paid' || (int) $attempt->provider_status !== \App\Services\Payments\ShamCashBillStatus::Paid->value
            || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()) {
            throw new DomainException('PAYMENT_CLEANING_COLLECTION_REQUIRED');
        }
    }

    public function reserveHeldCancellation(CleaningBooking $booking): void
    {
        if ($booking->payment_checkout_id === null) {
            return;
        }
        if (DB::transactionLevel() === 0) {
            throw new ConflictHttpException('PAYMENT_REFUND_TRANSACTION_REQUIRED');
        }
        try {
            $amount = ShamCashAmount::normalize((string) $booking->getRawOriginal('total_price'));
            $this->reserveReduction($booking, $amount, 'cleaning-cancel-'.$booking->id, 'customer_cancelled');
        } catch (DomainException $e) {
            throw new ConflictHttpException($e->getMessage(), $e);
        }
    }

    public function reserveReduction(CleaningBooking $booking, string $amount, string $intent, string $reason): void
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('PAYMENT_REFUND_TRANSACTION_REQUIRED');
        }
        $evidence = $this->assertCollected($booking);
        $remaining = ShamCashAmount::minorUnits($amount);
        if ($remaining > ShamCashAmount::minorUnits($evidence['remaining'])) {
            throw new DomainException('PAYMENT_CLEANING_REFUND_REVIEW_REQUIRED');
        }
        foreach ($evidence['allocations'] as $row) {
            $use = min($remaining, $row['remaining']);
            if ($use === 0) {
                continue;
            }
            $allocation = $row['allocation'];
            app(PaymentRefundService::class)->reserve($allocation->checkout_id, $allocation->id,
                ShamCashAmount::fromMinorUnits($use), 'cl-'.hash('sha256', $intent.':'.$allocation->id), $reason);
            $remaining -= $use;
        }
        if ($remaining !== 0) {
            throw new DomainException('PAYMENT_CLEANING_REFUND_REVIEW_REQUIRED');
        }
    }

    /** Customer collection projection is deliberately distinct from worker payout. */
    public function summary(CleaningBooking $booking): array
    {
        $visits = $booking->sessions()->orderBy('sequence')->lockForUpdate()->get();
        try {
            // A cancelled booking retains its historical signed total. Its
            // refundable balance must instead be fully reserved or refunded.
            $cancelled = $booking->status->value === 'cancelled';
            $evidence = $cancelled ? $this->evidence($booking) : $this->assertCollected($booking);
            if ($cancelled && $evidence['remaining'] !== '0.00') {
                throw new DomainException('PAYMENT_CLEANING_REFUND_REVIEW_REQUIRED');
            }
            $pending = bcsub($evidence['reserved'], $evidence['refunded'], 2);
            $status = $pending !== '0.00' ? 'refund_pending'
                : ($booking->status->value === 'cancelled' && $evidence['remaining'] === '0.00' ? 'refunded' : 'paid');
        } catch (DomainException) {
            $evidence = null;
            $pending = null;
            $status = 'review_required';
        }

        return $visits->map(function (CleaningBookingSession $visit) use ($booking, $visits, $evidence, $pending, $status): array {
            $single = $visits->count() === 1;
            $quoted = bcadd((string) $visit->getRawOriginal('total_price'), '0', 2);

            return [
                'visitId' => (int) $visit->id, 'quotedAmountSyp' => $quoted,
                'finalAmountSyp' => $booking->status->value === 'cancelled' ? '0.00' : null,
                // Multi-visit event collection is at booking level. Do not
                // invent a split of pending or confirmed refund amounts.
                'collectedAmountSyp' => $single ? $evidence['gross'] ?? null : null,
                'refundedAmountSyp' => $single ? $evidence['refunded'] ?? null : null,
                'refundPendingAmountSyp' => $single ? $pending : null,
                'bookingCollectedAmountSyp' => $evidence['gross'] ?? null,
                'bookingRefundedAmountSyp' => $evidence['refunded'] ?? null,
                'bookingRefundPendingAmountSyp' => $pending,
                'currency' => 'SYP', 'status' => $status, 'paymentMethod' => 'sham_cash',
                'paymentCheckoutId' => $booking->payment_checkout_id, 'workerSettlementStatus' => $visit->payment_status,
            ];
        })->all();
    }
}
