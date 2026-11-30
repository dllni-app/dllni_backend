<?php

declare(strict_types=1);

namespace App\Services\Coupons;

use App\Models\PlatformCoupon;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Resturants\Models\PromoCode;
use Modules\Supermarket\Models\SmCoupon;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Reserve usage on the existing commerce quote, not a second coupon ledger.
 * Coupon row locks serialize holds, normal redemption and hold conversion.
 */
final class CommercePaymentCouponHolds
{
    public static function count(string $kind, int $id, ?int $userId = null, bool $lock = false): int
    {
        if (! Schema::hasColumn('commerce_checkout_quotes', 'payment_coupon_checkout_id')) {
            return 0;
        }
        $query = DB::table('commerce_checkout_quotes')->where('payment_coupon_kind', $kind)
            ->where('payment_coupon_id', $id)->whereNotNull('payment_coupon_checkout_id');
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $count = $lock ? $query->orderBy('id')->lockForUpdate()->get(['id'])->count() : $query->count();
        if ($kind === 'platform' && Schema::hasColumn('cleaning_booking_quotes', 'payment_coupon_id')) {
            $cleaning = DB::table('cleaning_booking_quotes')->where('payment_coupon_id', $id)
                ->whereNotNull('payment_hold_checkout_id');
            if ($userId !== null) {
                $cleaning->where('customer_id', $userId);
            }
            $count += $lock ? $cleaning->orderBy('id')->lockForUpdate()->get(['id'])->count() : $cleaning->count();
        }
        return $count;
    }

    public static function legacyHasCapacity(PromoCode|SmCoupon $coupon, bool $lock = false): bool
    {
        $kind = $coupon instanceof PromoCode ? 'restaurant' : 'supermarket';
        $used = (int) ($coupon instanceof PromoCode ? $coupon->usage_count : $coupon->used_count);

        return $coupon->usage_limit === null || $used + self::count($kind, (int) $coupon->id, lock: $lock) < (int) $coupon->usage_limit;
    }

    public function reserve(object $quote, string $checkoutId, int $merchantId, string $code, float $subtotal, string $expectedDiscount, Closure $revalidate): array
    {
        $platform = app(PlatformCouponRedemptionService::class)->quoteForPlacement(
            (int) $quote->user_id, $quote->section, $code, $subtotal,
        );
        if ($platform !== null) {
            $coupon = $platform['coupon'];
            $kind = 'platform';
            if (number_format($platform['discount'], 2, '.', '') !== $expectedDiscount) {
                throw new ConflictHttpException('QUOTE_CHANGED');
            }
        } else {
            $kind = $quote->section;
            $coupon = $kind === 'restaurant'
                ? PromoCode::query()->where('restaurant_id', $merchantId)->whereRaw('UPPER(code) = ?', [mb_strtoupper(mb_trim($code))])->lockForUpdate()->first()
                : SmCoupon::query()->where('store_id', $merchantId)->whereRaw('UPPER(code) = ?', [mb_strtoupper(mb_trim($code))])->lockForUpdate()->first();
            if ($coupon === null || ! self::legacyHasCapacity($coupon, true)) {
                throw new ConflictHttpException('PAYMENT_COUPON_UNAVAILABLE');
            }
        }
        if ($expectedDiscount === '0.00') {
            throw new ConflictHttpException('PAYMENT_COUPON_UNAVAILABLE');
        }
        $revalidate(); // Repeat existing pricing/eligibility while coupon row is locked.

        DB::table('commerce_checkout_quotes')->where('id', $quote->id)->update([
            'payment_coupon_kind' => $kind,
            'payment_coupon_id' => $coupon->id,
            'payment_coupon_checkout_id' => $checkoutId,
        ]);

        return ['kind' => $kind, 'id' => (int) $coupon->id, 'fingerprint' => $this->fingerprint($coupon),
            'merchantFunded' => $kind !== 'platform' || $coupon->funding_type === PlatformCoupon::FUNDING_MERCHANT];
    }

    /** Must run in the finalization/release transaction. Keep hold on rollback. */
    public function release(object $quote, string $checkoutId, array $hold, bool $forPlacement): ?Model
    {
        if ($quote->payment_coupon_checkout_id !== $checkoutId || $quote->payment_coupon_kind !== $hold['kind']
            || (int) $quote->payment_coupon_id !== (int) $hold['id']) {
            throw new ConflictHttpException('PAYMENT_COUPON_HOLD_MISSING');
        }
        $coupon = match ($hold['kind']) {
            'platform' => PlatformCoupon::query()->lockForUpdate()->find($hold['id']),
            'restaurant' => PromoCode::query()->lockForUpdate()->find($hold['id']),
            'supermarket' => SmCoupon::query()->lockForUpdate()->find($hold['id']),
            default => throw new ConflictHttpException('PAYMENT_COUPON_HOLD_MISSING'),
        };
        if ($forPlacement && ($coupon === null || ! hash_equals($hold['fingerprint'], $this->fingerprint($coupon)))) {
            throw new ConflictHttpException('QUOTE_CHANGED');
        }
        DB::table('commerce_checkout_quotes')->where('id', $quote->id)->update([
            'payment_coupon_kind' => null, 'payment_coupon_id' => null, 'payment_coupon_checkout_id' => null,
        ]);

        return $coupon;
    }

    public function assertAndRecordPlacement(Model $order, array $hold, Model $coupon): void
    {
        $actual = match ($hold['kind']) {
            'platform' => $order->platform_coupon_id,
            'restaurant' => $order->promo_code_id,
            'supermarket' => $order->coupon_id,
        };
        if ((int) $actual !== (int) $coupon->id) {
            throw new ConflictHttpException('QUOTE_CHANGED');
        }
        if ($hold['kind'] !== 'platform') {
            // PlatformCouponRedemptionService already increments its own counter.
            $coupon->increment($hold['kind'] === 'restaurant' ? 'usage_count' : 'used_count');
        }
    }

    private function fingerprint(Model $coupon): string
    {
        $attributes = $coupon->getAttributes();
        // Usage changes by other valid customers do not change held terms.
        foreach (['used_count', 'usage_count', 'updated_at', 'notification_sent_at'] as $key) {
            unset($attributes[$key]);
        }
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }
}
