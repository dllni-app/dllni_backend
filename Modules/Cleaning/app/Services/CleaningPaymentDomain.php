<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\User;
use App\Services\Coupons\PlatformCouponRedemptionService;
use App\Services\Payments\PaymentCheckoutDomain;
use App\Services\Payments\ShamCashAmount;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Http\Controllers\API\CleaningV3CreateBookingController;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Customer collection adapter; the signed V3 writer remains the booking authority. */
final class CleaningPaymentDomain implements PaymentCheckoutDomain
{
    private ?string $finalizingId = null;

    public function prepare(int $userId, string $quoteId, string $checkoutId): array
    {
        if ((config('shamcash.cleaning_required') !== true
                && config('cleaning_v3_catalog.dual_payment_enabled', false) !== true)
            || ! config('cleaning_v3_catalog.new_booking_admission_enabled', false)
            || ! config('cleaning_v3_catalog.admin_publication_enabled', false)) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }
        DB::table('cleaning_v3_catalog_publication')->where('id', 1)->sharedLock()->first();
        $quote = DB::table('cleaning_booking_quotes')->where('id', $quoteId)->where('customer_id', $userId)
            ->where('contract_version', 'v3')->lockForUpdate()->first();
        if ($quote === null) {
            if (DB::table('cleaning_v3_live_extension_quotes')->where('id', $quoteId)->where('customer_id', $userId)->exists()) {
                try {
                    return app(CleaningV3LiveExtensionService::class)->prepareElectronicPayment($userId, $quoteId, $checkoutId);
                } catch (DomainException $e) {
                    throw new ConflictHttpException($e->getMessage(), $e);
                }
            }
            throw new NotFoundHttpException('QUOTE_NOT_FOUND');
        }
        if ($quote->cleaning_booking_id !== null || $quote->payment_hold_checkout_id !== null) {
            throw new ConflictHttpException('PAYMENT_QUOTE_ALREADY_USED');
        }
        $at = CarbonImmutable::now('UTC');
        try {
            [$request, $confirmation, $draft] = $this->requestFromQuote($quote);
            [$preferences, $data, $review, $snapshot, $coupon, $catalog, $answers, $requests, $allocation] =
                app(CleaningV3CreateBookingController::class)->reviewDraft($request, $quote, $confirmation, $draft, $at);
            if ($coupon !== null) {
                app(PlatformCouponRedemptionService::class)->assertUsageStillAvailable($coupon, $userId);
            }
            $amendment = $snapshot['amendment'] ?? null;
            $oldBooking = null;
            if ($amendment !== null) {
                [$oldBooking, $oldVisits, $previousQuote] = app(CleaningV3PendingRevisionService::class)
                    ->lock($userId, $amendment['bookingId'], $amendment['previousRevision']);
                if ($oldBooking->payment_checkout_id === null || $previousQuote->id !== $amendment['previousQuoteId']
                    || (int) $oldBooking->catalog_version_id !== (int) $quote->catalog_version_id) {
                    throw new DomainException('V3_PRICE_REVISION_FROZEN_OR_STALE');
                }
                app(CleaningV3PendingRevisionService::class)->assertSameVisits($oldVisits, $data, $review);
                if (($data['event'] ?? null) !== null || ($data['recurrenceRule'] ?? null) !== null
                    || $oldVisits->count() !== 1 || $coupon !== null || $allocation !== []) {
                    throw new DomainException('V3_REVISION_RESOURCES_REVIEW_REQUIRED');
                }
                // A fully funded replacement is not a new booking and cannot
                // acquire another number or consume a second initial bill.
                app(CleaningCustomerPayment::class)->assertCollected($oldBooking);
            } elseif ($snapshot['pricingRevision'] !== 1) {
                throw new DomainException('INVALID_V3_PRICE_REVISION');
            }
            app(CleaningV3MaterialPreparation::class)->assertAvailableForCheckout($snapshot, $data, $catalog, $oldBooking);
            $daily = isset($snapshot['dailyAppointments']);
            $recurring = ($data['recurrenceRule'] ?? null) !== null;
            if (($recurring && (! $daily || ! config('cleaning_v3_catalog.independent_daily_bookings_enabled', false)))
                || ($daily && (! $recurring || ($data['event'] ?? null) !== null))) {
                throw new DomainException('PAYMENT_CLEANING_DAILY_BOOKINGS_REQUIRED');
            }
            $amount = ShamCashAmount::normalize($snapshot['totalWithAdditionalWorkerFees']);
            // The approved no-charge path is for deltas on existing bookings.
            if ($amount === '0.00' && $oldBooking === null) {
                throw new DomainException('PAYMENT_CLEANING_INITIAL_ZERO_UNSUPPORTED');
            }
            $sum = 0;
            foreach ($snapshot['commercialReview']['visits'] as $row) {
                $minor = ShamCashAmount::minorUnits($row['totalAmountSyp']);
                if ($minor > 9999999999) {
                    throw new DomainException('V3_BOOKING_AMOUNT_LIMIT');
                }
                $sum += $minor;
            }
            if ($sum !== ShamCashAmount::minorUnits($amount) || (! $daily && $sum > 9999999999)) {
                throw new DomainException('PAYMENT_CLEANING_ALLOCATION_MISMATCH');
            }
            $schedule = [];
            foreach ($data['appointments'] as $appointment) {
                foreach ($appointment['visits'] as $visit) {
                    if (CarbonImmutable::parse($visit['startAt'])->lte($at->addMinutes(10))) {
                        throw new DomainException('PAYMENT_CLEANING_SCHEDULE_TOO_SOON');
                    }
                    $schedule[] = [$visit['startAt'], $visit['endAt']];
                }
            }
            sort($schedule);
            // Requotes for the same address and scheduled intervals share the
            // active subject, even when the price or selected options change.
            $subject = 'schedule:'.hash('sha256', json_encode([$preferences['address']['addressId'], $schedule], JSON_THROW_ON_ERROR));
            $difference = $oldBooking === null ? $amount : bcsub($amount, (string) $oldBooking->getRawOriginal('total_price'), 2);
            if ($oldBooking !== null) {
                $subject = 'booking:'.$oldBooking->id;
                $oldBooking->forceFill(['payment_change_hold_id' => $checkoutId])->saveQuietly();
            }
            $equipmentIds = [];
            foreach ($allocation as $entries) {
                foreach ($entries as $pool) {
                    foreach ($pool as $entry) {
                        $equipmentIds[] = DB::table('cleaning_equipment_reservations')->insertGetId([
                            'cleaning_special_service_equipment_id' => $entry['assetId'],
                            'payment_protected_asset_id' => $entry['assetId'],
                            'payment_quote_id' => $quote->id,
                            'reserved_from' => CarbonImmutable::createFromTimestampUTC($entry['from']),
                            'reserved_until' => CarbonImmutable::createFromTimestampUTC($entry['until']),
                            'status' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }
            DB::table('cleaning_booking_quotes')->where('id', $quote->id)->update([
                'payment_hold_checkout_id' => $checkoutId, 'payment_coupon_id' => $coupon?->id,
            ]);

            return [
                'subject' => $subject, 'purpose' => $oldBooking === null ? 'initial' : 'delta', 'fingerprint' => $quote->request_hash,
                'amount' => bccomp($difference, '0', 2) > 0 ? $difference : '0.00', 'currencyId' => 2,
                'reservation' => [
                    'reviewedAt' => $at->toIso8601String(), 'quoteId' => $quote->id,
                    'draftDigest' => $this->draftDigest($draft), 'couponId' => $coupon?->id,
                    'equipmentIds' => $equipmentIds,
                    'bookingId' => $oldBooking?->id, 'reviewedTotal' => $amount, 'difference' => $difference,
                    'previousTotal' => $oldBooking === null ? null : bcadd((string) $oldBooking->getRawOriginal('total_price'), '0', 2),
                ],
            ];
        } catch (DomainException $e) {
            throw new ConflictHttpException($e->getMessage(), $e);
        }
    }

    public function finalize(object $checkout): array
    {
        if (DB::transactionLevel() === 0 || $this->finalizingId !== null || $checkout->section !== 'cleaning'
            || ! in_array($checkout->purpose, ['initial', 'delta'], true)
            || ! in_array($checkout->state, ['paid_pending_finalization', 'no_charge_pending_finalization'], true)) {
            throw new DomainException('PAYMENT_CLEANING_FINALIZATION_REQUIRED');
        }
        $stored = DB::table('customer_payment_checkouts')->where('id', $checkout->id)->lockForUpdate()->first();
        if ($stored === null || $stored->state !== $checkout->state || $stored->section !== 'cleaning'
            || $stored->quote_id !== $checkout->quote_id || $stored->quote_fingerprint !== $checkout->quote_fingerprint
            || (int) $stored->user_id !== (int) $checkout->user_id || $stored->exception_code !== null) {
            throw new DomainException('PAYMENT_CLEANING_FINALIZATION_REQUIRED');
        }
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkout->id)->lockForUpdate()->first();
        $zero = ShamCashAmount::minorUnits((string) $stored->amount) === 0;
        if (($zero && ($checkout->purpose !== 'delta' || $attempt !== null || $stored->state !== 'no_charge_pending_finalization'))
            || (! $zero && ($stored->state !== 'paid_pending_finalization' || $attempt === null || ! $attempt->mapping_verified || $attempt->state !== 'paid'
            || (int) $attempt->provider_status !== 4 || $attempt->provider_tran_id === null
            || DB::table('customer_payment_events')->where('provider_account', $attempt->provider_account)
                ->where('bill_no', $attempt->bill_no)->where('state', 'pending')->exists()))) {
            throw new DomainException('PAYMENT_CLEANING_FINALIZATION_REQUIRED');
        }
        CleaningCustomerPayment::beginWritePhase($checkout->id, 'finalizing');
        $this->finalizingId = $checkout->id;
        try {
            if (isset($this->reservation($checkout)['extensionId'])) {
                return app(CleaningV3LiveExtensionService::class)->finalizeElectronicPayment($checkout);
            }
            $receipt = app(CleaningV3CreateBookingController::class)->finalizePaid($checkout);
            $allocations = [];
            foreach ($receipt['bookings'] as $row) {
                $booking = CleaningBooking::query()->whereKey($row['bookingId'])
                    ->where('customer_id', $checkout->user_id)->lockForUpdate()->firstOrFail();
                $amount = ShamCashAmount::normalize($row['amount']);
                if ($amount !== ShamCashAmount::normalize((string) $booking->getRawOriginal('total_price'))
                    || ($checkout->purpose === 'initial' && $booking->payment_checkout_id !== $checkout->id)
                    || ($checkout->purpose === 'delta' && ((int) $booking->id !== (int) $this->reservation($checkout)['bookingId']
                        || count($receipt['bookings']) !== 1 || $booking->payment_checkout_id === null))) {
                    throw new DomainException('PAYMENT_CLEANING_ALLOCATION_MISMATCH');
                }
                $allocations[] = ['type' => 'cleaning_booking', 'id' => (string) $booking->id,
                    'amount' => $checkout->purpose === 'initial' ? $amount : ShamCashAmount::normalize((string) $checkout->amount)];
            }

            return ['receipt' => $receipt, 'allocations' => $allocations];
        } finally {
            $this->finalizingId = null;
            CleaningCustomerPayment::endWritePhase($checkout->id);
        }
    }

    public function assertFinalizing(object $checkout): void
    {
        if (DB::transactionLevel() === 0 || $this->finalizingId !== $checkout->id) {
            throw new DomainException('PAYMENT_CLEANING_FINALIZATION_REQUIRED');
        }
    }

    public function permitsCreation(CleaningBooking $booking): bool
    {
        return $this->finalizingId !== null && $booking->payment_checkout_id === $this->finalizingId;
    }

    public function confirmedRequest(object $checkout): array
    {
        $this->assertFinalizing($checkout);
        $quote = $this->lockedQuote($checkout);
        [$request, $confirmation, $draft] = $this->requestFromQuote($quote);
        $hold = $this->reservation($checkout);
        if (! hash_equals($checkout->quote_fingerprint, $quote->request_hash)
            || ! hash_equals($hold['draftDigest'], $this->draftDigest($draft))
            || ShamCashAmount::normalize($confirmation['acceptedTotalSyp']) !== ($hold['reviewedTotal'] ?? ShamCashAmount::normalize((string) $checkout->amount))) {
            throw new DomainException('PAYMENT_CLEANING_QUOTE_CHANGED');
        }

        return [$request, $confirmation, $draft];
    }

    public function reviewedAt(object $checkout): CarbonImmutable
    {
        return CarbonImmutable::parse($this->reservation($checkout)['reviewedAt'])->utc();
    }

    public function releaseHoldsForPlacement(object $checkout, object $quote): void
    {
        $this->assertFinalizing($checkout);
        $this->releaseHolds($checkout, $quote);
    }

    public function release(object $checkout): void
    {
        CleaningCustomerPayment::beginWritePhase($checkout->id, 'releasing');
        try {
            if (isset($this->reservation($checkout)['extensionId'])) {
                app(CleaningV3LiveExtensionService::class)->releaseElectronicPayment($checkout);

                return;
            }
            $this->releaseHolds($checkout, $this->lockedQuote($checkout));
            $bookingId = $this->reservation($checkout)['bookingId'] ?? null;
            if ($bookingId !== null) {
                $booking = CleaningBooking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
                if ($booking->payment_change_hold_id !== $checkout->id) {
                    throw new DomainException('PAYMENT_CLEANING_HOLD_MISSING');
                }
                $booking->forceFill(['payment_change_hold_id' => null])->saveQuietly();
            }
        } finally {
            CleaningCustomerPayment::endWritePhase($checkout->id);
        }
    }

    public function applyRevisionDelta(object $checkout, CleaningBooking $booking, array $snapshot): void
    {
        $this->assertFinalizing($checkout);
        $hold = $this->reservation($checkout);
        $old = ShamCashAmount::normalize((string) $booking->getRawOriginal('total_price'));
        $new = ShamCashAmount::normalize($snapshot['totalWithAdditionalWorkerFees']);
        $delta = bcsub($new, $old, 2);
        if ($checkout->purpose !== 'delta' || $booking->payment_change_hold_id !== $checkout->id
            || (int) $booking->id !== (int) $hold['bookingId'] || $old !== $hold['previousTotal']
            || $new !== $hold['reviewedTotal'] || $delta !== $hold['difference']
            || (bccomp($delta, '0', 2) > 0 ? $delta : '0.00') !== ShamCashAmount::normalize((string) $checkout->amount)) {
            throw new DomainException('PAYMENT_CLEANING_DELTA_MISMATCH');
        }
        if (bccomp($delta, '0', 2) < 0) {
            app(CleaningCustomerPayment::class)->reserveReduction($booking, bcsub('0', $delta, 2), 'revision-'.$checkout->id, 'cleaning_price_reduced');
        }
    }

    private function releaseHolds(object $checkout, object $quote): void
    {
        $hold = $this->reservation($checkout);
        if (DB::transactionLevel() === 0 || $quote->payment_hold_checkout_id !== $checkout->id
            || $quote->cleaning_booking_id !== null || (int) $quote->payment_coupon_id !== (int) $hold['couponId']) {
            throw new DomainException('PAYMENT_CLEANING_HOLD_MISSING');
        }
        if ($hold['couponId'] !== null) {
            \App\Models\PlatformCoupon::query()->whereKey($hold['couponId'])->lockForUpdate()->firstOrFail();
        }
        $rows = DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote->id)->orderBy('id')->get();
        $assets = $rows->pluck('cleaning_special_service_equipment_id')->unique()->sort()->values();
        CleaningSpecialServiceEquipment::query()->whereIn('id', $assets)->orderBy('id')->lockForUpdate()->get();
        $rows = DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote->id)->orderBy('id')->lockForUpdate()->get();
        $actual = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $expected = array_map('intval', $hold['equipmentIds']);
        sort($expected);
        if ($actual !== $expected || $rows->contains(fn ($row) => $row->status !== 'reserved' || $row->cleaning_booking_id !== null
            || $row->cleaning_booking_session_id !== null)) {
            throw new DomainException('PAYMENT_CLEANING_HOLD_MISSING');
        }
        DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote->id)->delete();
        DB::table('cleaning_booking_quotes')->where('id', $quote->id)->update([
            'payment_hold_checkout_id' => null, 'payment_coupon_id' => null,
        ]);
    }

    private function lockedQuote(object $checkout): object
    {
        $quote = DB::table('cleaning_booking_quotes')->where('id', $checkout->quote_id)->where('customer_id', $checkout->user_id)
            ->where('contract_version', 'v3')->lockForUpdate()->first();
        if ($quote === null || $quote->payment_hold_checkout_id !== $checkout->id) {
            throw new DomainException('PAYMENT_CLEANING_HOLD_MISSING');
        }

        return $quote;
    }

    private function requestFromQuote(object $quote): array
    {
        $envelope = json_decode((string) $quote->snapshot, true, 64, JSON_THROW_ON_ERROR);
        $snapshot = $envelope['snapshot'];
        $draft = json_decode((string) $quote->v3_confirmed_draft, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($draft) || ($snapshot['paymentMethod'] ?? null) !== 'sham_cash'
            || ($snapshot['paymentStatus'] ?? null) !== 'unpaid') {
            throw new DomainException('PAYMENT_CLEANING_QUOTE_REQUIRED');
        }
        $owner = User::query()->findOrFail($quote->customer_id);
        $request = Request::create('/internal/cleaning/payment', 'POST', $draft);
        $request->headers->set('Content-Type', 'application/json');
        $request->setJson(new \Symfony\Component\HttpFoundation\InputBag($draft));
        $request->setUserResolver(static fn () => $owner);
        $confirmation = [
            'quoteId' => $quote->id, 'idempotencyKey' => $quote->idempotency_key,
            'requestHash' => $quote->request_hash, 'quoteSignature' => $quote->signature,
            'acceptedTotalSyp' => $snapshot['totalWithAdditionalWorkerFees'],
            'pricingRevision' => $snapshot['pricingRevision'],
            'pricingFingerprint' => $snapshot['commercialReview']['pricingFingerprint'],
            'draftFingerprint' => $snapshot['commercialReview']['draftFingerprint'],
        ];

        return [$request, $confirmation, $draft];
    }

    private function reservation(object $checkout): array
    {
        return json_decode((string) $checkout->reservation_reference, true, 32, JSON_THROW_ON_ERROR);
    }

    private function draftDigest(array $draft): string
    {
        $sort = function (array $data) use (&$sort): array {
            if (! array_is_list($data)) {
                ksort($data);
            }
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $data[$key] = $sort($value);
                }
            }

            return $data;
        };

        return hash('sha256', json_encode($sort($draft), JSON_THROW_ON_ERROR));
    }
}
