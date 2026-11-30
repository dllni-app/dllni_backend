<?php

declare(strict_types=1);

namespace Modules\Resturants\Services;

use App\Services\MerchantOrderFinancialSnapshotService;
use App\Services\Payments\ShamCashAmount;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\OrderItem;
use Modules\Resturants\Models\Product;
use Modules\Resturants\Support\RestaurantOwnerContext;
use Modules\User\Services\CommercePaymentAdmission;
use Modules\User\Services\CommercePaymentRefunds;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RestaurantOwnerOrderItemService
{
    public function addItem(
        Order $order,
        Product $product,
        int $quantity,
        ?int $substituteProductId = null,
        ?string $specialInstructions = null
    ): Order {
        return DB::transaction(function () use ($order, $product, $quantity, $substituteProductId, $specialInstructions) {
            $this->assertPromotionOrderNotEditable($order);
            // Match customer cart pricing: best of direct markdown and active offer.
            $unitPrice = $product->effectivePrice();

            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'substitute_product_id' => $substituteProductId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $unitPrice * $quantity,
                'special_instructions' => $specialInstructions,
            ]);

            return $this->recalculateTotals($order);
        });
    }

    public function updateItem(
        Order $order,
        OrderItem $item,
        ?int $quantity = null,
        mixed $substituteProductId = null,
        bool $setSubstituteProduct = false,
        mixed $specialInstructions = null,
        bool $setSpecialInstructions = false
    ): Order {
        return DB::transaction(function () use (
            $order,
            $item,
            $quantity,
            $substituteProductId,
            $setSubstituteProduct,
            $specialInstructions,
            $setSpecialInstructions
        ) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->payment_checkout_id !== null) {
                if ($quantity === null || $setSubstituteProduct || $setSpecialInstructions) {
                    throw new ConflictHttpException('PAYMENT_ORDER_AMOUNT_IMMUTABLE');
                }

                return $this->reducePaid($order, $item, $quantity);
            }
            $this->assertPromotionOrderNotEditable($order);
            $updates = [];

            if ($quantity !== null) {
                $updates['quantity'] = $quantity;
                $updates['total_price'] = ((float) $item->unit_price) * $quantity;
            }

            if ($setSubstituteProduct) {
                $updates['substitute_product_id'] = $substituteProductId;
            }

            if ($setSpecialInstructions) {
                $updates['special_instructions'] = $specialInstructions;
            }

            if ($updates !== []) {
                $item->update($updates);
            }

            return $this->recalculateTotals($order);
        });
    }

    public function removeItem(Order $order, OrderItem $item): Order
    {
        return DB::transaction(function () use ($order, $item) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->payment_checkout_id !== null) {
                return $this->reducePaid($order, $item, 0);
            }
            $this->assertPromotionOrderNotEditable($order);
            $item->delete();

            return $this->recalculateTotals($order);
        });
    }

    public function recalculateTotals(Order $order): Order
    {
        $subtotal = (float) $order->orderItems()->sum('total_price');
        $discountAmount = min((float) ($order->discount_amount ?? 0), $subtotal);
        $taxAmount = (float) ($order->tax_amount ?? 0);
        $serviceFee = (float) ($order->service_fee ?? 0);
        $totalAmount = max(0, $subtotal - $discountAmount + $taxAmount + $serviceFee);

        $order->update([
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'total_amount' => $totalAmount,
        ]);

        return $order->fresh();
    }

    private function reducePaid(Order $order, OrderItem $item, int $quantity): Order
    {
        app(RestaurantOwnerContext::class)->ensureOwnedOrder($order);
        if (! in_array($order->status, [OrderStatus::Pending, OrderStatus::Accepted], true)
            || ! empty($order->promotion_snapshot['appliedPromotions'])
            || (float) $order->promotion_discount_amount !== 0.0
            || $order->financial_reversed_at !== null) {
            throw new ConflictHttpException('PAYMENT_REDUCTION_FUNDING_REVIEW_REQUIRED');
        }
        $item = $order->orderItems()->whereKey($item->id)->lockForUpdate()->firstOrFail();
        if ($quantity < 0 || $quantity > $item->quantity) {
            throw new ConflictHttpException('PAYMENT_ORDER_AMOUNT_IMMUTABLE');
        }
        if ($quantity === $item->quantity) {
            return $order;
        }
        $before = $order->orderItems()->get();
        if ($quantity === 0 && $before->count() === 1) {
            throw new ConflictHttpException('PAYMENT_LAST_ITEM_REQUIRES_CANCELLATION');
        }
        $unit = ShamCashAmount::minorUnits((string) $item->unit_price);
        $originalUnit = ShamCashAmount::minorUnits((string) $item->original_unit_price);
        $oldLine = ShamCashAmount::minorUnits((string) $item->total_price);
        $oldOriginalLine = ShamCashAmount::minorUnits((string) $item->original_total_price);
        $newLine = $unit * $quantity;
        $newOriginalLine = $originalUnit * $quantity;
        $removed = $oldLine - $newLine;
        $oldSubtotal = ShamCashAmount::minorUnits((string) $order->subtotal);
        $oldOriginalSubtotal = ShamCashAmount::minorUnits((string) $order->original_items_subtotal);
        $oldDiscount = ShamCashAmount::minorUnits((string) $order->discount_amount);
        $oldTotal = ShamCashAmount::minorUnits((string) $order->total_amount);
        if ($originalUnit < $unit || $oldLine !== $unit * $item->quantity || $removed < 0 || $removed > $oldSubtotal
            || $oldOriginalLine !== $originalUnit * $item->quantity || $oldDiscount > $oldSubtotal
            || (float) $item->promotion_discount_amount !== 0.0 || (int) $item->reward_quantity !== 0
            || $before->sum(fn (OrderItem $line): int => ShamCashAmount::minorUnits((string) $line->total_price)) !== $oldSubtotal
            || $before->sum(fn (OrderItem $line): int => ShamCashAmount::minorUnits((string) $line->original_total_price)) !== $oldOriginalSubtotal) {
            throw new ConflictHttpException('PAYMENT_REDUCTION_MISMATCH');
        }
        // Existing merchant edit rule retains the redeemed discount, capped at
        // the remaining subtotal. Never reprice against today's coupon/catalog.
        $nextSubtotal = $oldSubtotal - $removed;
        $nextOriginalSubtotal = $oldOriginalSubtotal - ($oldOriginalLine - $newOriginalLine);
        $nextDiscount = min($oldDiscount, $nextSubtotal);
        $delta = $removed - ($oldDiscount - $nextDiscount);
        if ($delta < 0 || $delta > $oldTotal || $nextOriginalSubtotal < $nextSubtotal) {
            throw new ConflictHttpException('PAYMENT_REDUCTION_MISMATCH');
        }
        $amounts = [
            'subtotal' => ShamCashAmount::fromMinorUnits($nextSubtotal),
            'original_items_subtotal' => ShamCashAmount::fromMinorUnits($nextOriginalSubtotal),
            'discount_amount' => ShamCashAmount::fromMinorUnits($nextDiscount),
            'total_amount' => ShamCashAmount::fromMinorUnits($oldTotal - $delta),
        ];
        $key = 'commerce-reduce-'.$order->id.'-'.$item->id.'-'.$item->quantity.'-'.$quantity;
        $refundId = app(CommercePaymentRefunds::class)->reserveReduction($order, $delta, $key);

        return app(CommercePaymentAdmission::class)->executeReduction($order, $refundId, $amounts,
            function () use ($order, $item, $quantity, $newLine, $newOriginalLine, $amounts, $nextOriginalSubtotal, $nextSubtotal, $before, $refundId): Order {
                $previous = $item->getAttributes();
                if ($quantity === 0) {
                    app(\Modules\User\Services\CommercePaymentResourceProtection::class)->detachReducedLine($order, (int) $item->id);
                    $item->delete();
                } else {
                    $item->update(['quantity' => $quantity, 'total_price' => ShamCashAmount::fromMinorUnits($newLine),
                        'original_total_price' => ShamCashAmount::fromMinorUnits($newOriginalLine)]);
                }
                $order->update($amounts + ['promotion_snapshot' => array_replace($order->promotion_snapshot ?? [], [
                    'ordinaryDiscount' => (float) ShamCashAmount::fromMinorUnits($nextOriginalSubtotal - $nextSubtotal),
                ])]);
                $ingredients = app(RestaurantInventoryConsumptionService::class)->reducePaymentConsumption($order, $before);
                app(MerchantOrderFinancialSnapshotService::class)->reduceRestaurant($order, $refundId, $ingredients);
                activity('orders')->performedOn($order)->withProperties([
                    'payment_refund_id' => $refundId, 'previous_item' => $previous, 'remaining_quantity' => $quantity,
                ])->log('paid_order_item_reduced');

                return $order->fresh();
            });
    }

    private function assertPromotionOrderNotEditable(Order $order): void
    {
        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        abort_if($locked->payment_checkout_id !== null, 409, 'PAYMENT_ORDER_AMOUNT_IMMUTABLE');
        abort_if(! empty($locked->promotion_snapshot['appliedPromotions']), 409, 'PROMOTION_ORDER_ITEMS_LOCKED');
    }
}
