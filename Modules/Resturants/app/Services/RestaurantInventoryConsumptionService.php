<?php

declare(strict_types=1);

namespace Modules\Resturants\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Resturants\Models\InventoryItem;
use Modules\Resturants\Models\Order;

/** Tracks ingredient consumption so an order cancellation can restore exactly what was used. */
final class RestaurantInventoryConsumptionService
{
    /** Must be called inside the transaction holding the restaurant order row lock. */
    public function consume(Order $order): void
    {
        if ($order->payment_checkout_id !== null) {
            $checkout = DB::table('customer_payment_checkouts')->where('id', $order->payment_checkout_id)->first();
            if ($checkout === null || $checkout->state !== 'completed') {
                throw ValidationException::withMessages(['inventory' => 'PAYMENT_INVENTORY_HOLD_REQUIRED']);
            }
            $reservation = json_decode($checkout->reservation_reference, true, 32, JSON_THROW_ON_ERROR);
            $recorded = DB::table('restaurant_order_inventory_consumptions')->where('order_id', $order->id)
                ->orderBy('inventory_item_id')->lockForUpdate()->get();
            $actual = $recorded->filter(fn ($row): bool => (float) $row->quantity_consumed > 0)->values()->map(fn ($row): array => [
                'inventoryItemId' => (int) $row->inventory_item_id,
                'quantity' => number_format((float) $row->quantity_consumed, 4, '.', ''),
            ])->all();
            $expected = $order->financial_snapshot['payment_reduction_ingredients'] ?? $reservation['ingredients'];
            if ($recorded->contains(fn ($row): bool => $row->restored_at !== null)
                || $actual !== $this->canonicalHolds($expected)) {
                throw ValidationException::withMessages(['inventory' => 'PAYMENT_INVENTORY_HOLD_REQUIRED']);
            }

            return; // The electronic checkout already consumed the held stock.
        }
        foreach ($this->requirements((int) $order->restaurant_id, $order->orderItems()->get()) as $hold) {
            $this->deduct((int) $order->restaurant_id, $hold);
            $this->recordConsumption($order, $hold);
        }
    }

    /** Use the same recipe requirements for a reviewed cart, before charging. */
    public function holdForPayment(int $restaurantId, iterable $lines): array
    {
        $this->requireTransaction();
        $holds = $this->requirements($restaurantId, $lines);
        foreach ($holds as $hold) {
            $this->deduct($restaurantId, $hold);
        }

        return $holds;
    }

    public function transferPaymentHold(Order $order, array $holds): void
    {
        $this->requireTransaction();
        if ($order->payment_checkout_id === null
            || $this->canonicalHolds($holds) !== $this->requirements((int) $order->restaurant_id, $order->orderItems()->get())) {
            throw ValidationException::withMessages(['inventory' => 'PAYMENT_RECIPE_CHANGED']);
        }
        foreach ($holds as $hold) {
            InventoryItem::query()->where('restaurant_id', $order->restaurant_id)
                ->lockForUpdate()->findOrFail($hold['inventoryItemId']);
            $this->recordConsumption($order, $hold);
        }
    }

    public function releasePaymentHold(int $restaurantId, array $holds): void
    {
        $this->requireTransaction();
        foreach ($holds as $hold) {
            $ingredient = InventoryItem::query()->where('restaurant_id', $restaurantId)
                ->lockForUpdate()->findOrFail($hold['inventoryItemId']);
            $ingredient->quantity = round((float) $ingredient->quantity + (float) $hold['quantity'], 4);
            $ingredient->save();
        }
    }

    /** Release only the ingredients no longer needed by an authorized reduction. */
    public function reducePaymentConsumption(Order $order, iterable $previousLines): array
    {
        $this->requireTransaction();
        $previous = $this->requirements((int) $order->restaurant_id, $previousLines);
        $next = $this->requirements((int) $order->restaurant_id, $order->orderItems()->get());
        $entries = DB::table('restaurant_order_inventory_consumptions')->where('order_id', $order->id)
            ->orderBy('inventory_item_id')->lockForUpdate()->get();
        $actual = $entries->filter(fn ($row): bool => (float) $row->quantity_consumed > 0)->values()->map(fn ($row): array => [
            'inventoryItemId' => (int) $row->inventory_item_id,
            'quantity' => number_format((float) $row->quantity_consumed, 4, '.', ''),
        ])->all();
        if ($entries->contains(fn ($row): bool => $row->restored_at !== null) || $actual !== $previous) {
            throw ValidationException::withMessages(['inventory' => 'PAYMENT_RECIPE_CHANGED']);
        }
        $remaining = collect($next)->keyBy('inventoryItemId');
        foreach ($next as $hold) {
            $entry = $entries->firstWhere('inventory_item_id', $hold['inventoryItemId']);
            if ($entry === null || (float) $hold['quantity'] > (float) $entry->quantity_consumed) {
                throw ValidationException::withMessages(['inventory' => 'PAYMENT_RECIPE_CHANGED']);
            }
        }
        foreach ($entries as $entry) {
            $quantity = (float) ($remaining->get((int) $entry->inventory_item_id)['quantity'] ?? 0);
            $released = round((float) $entry->quantity_consumed - $quantity, 4);
            if ($released > 0) {
                $this->releasePaymentHold((int) $order->restaurant_id, [
                    ['inventoryItemId' => (int) $entry->inventory_item_id, 'quantity' => number_format($released, 4, '.', '')],
                ]);
                DB::table('restaurant_order_inventory_consumptions')->where('id', $entry->id)->update([
                    'quantity_consumed' => number_format($quantity, 4, '.', ''), 'updated_at' => now(),
                ]);
            }
        }

        return $next;
    }

    public function restore(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $entries = DB::table('restaurant_order_inventory_consumptions')
                ->where('order_id', $order->id)
                ->whereNull('restored_at')
                ->orderBy('inventory_item_id')
                ->lockForUpdate()->get();
            foreach ($entries as $entry) {
                $ingredient = InventoryItem::query()->lockForUpdate()->find($entry->inventory_item_id);
                if ($ingredient !== null) {
                    $ingredient->quantity = round((float) $ingredient->quantity + (float) $entry->quantity_consumed, 4);
                    $ingredient->save();
                }
                DB::table('restaurant_order_inventory_consumptions')
                    ->where('id', $entry->id)->whereNull('restored_at')
                    ->update(['restored_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    private function requirements(int $restaurantId, iterable $lines): array
    {
        $requirements = [];
        foreach ($lines as $line) {
            $productId = (int) ($line->substitute_product_id ?: $line->product_id);
            $items = DB::table('inventory_item_product')
                ->join('inventory_items', 'inventory_items.id', '=', 'inventory_item_product.inventory_item_id')
                ->where('inventory_item_product.product_id', $productId)
                ->where('inventory_items.restaurant_id', $restaurantId)
                ->select('inventory_item_product.inventory_item_id', 'inventory_item_product.quantity_used')
                ->get();
            foreach ($items as $item) {
                $id = (int) $item->inventory_item_id;
                $requirements[$id] = ($requirements[$id] ?? 0.0)
                    + (float) $item->quantity_used * (int) $line->quantity;
            }
        }

        ksort($requirements, SORT_NUMERIC);
        $holds = [];
        foreach ($requirements as $itemId => $used) {
            $used = round($used, 4);
            if ($used <= 0) {
                continue;
            }
            $holds[] = ['inventoryItemId' => (int) $itemId, 'quantity' => number_format($used, 4, '.', '')];
        }

        return $holds;
    }

    private function deduct(int $restaurantId, array $hold): void
    {
        $ingredient = InventoryItem::query()->where('restaurant_id', $restaurantId)
            ->lockForUpdate()->findOrFail($hold['inventoryItemId']);
        $used = (float) $hold['quantity'];
        if (round((float) $ingredient->quantity, 4) < $used) {
            throw ValidationException::withMessages(['inventory' => "Insufficient inventory for {$ingredient->name}."]);
        }
        $ingredient->quantity = round((float) $ingredient->quantity - $used, 4);
        $ingredient->save();
    }

    private function recordConsumption(Order $order, array $hold): void
    {
        DB::table('restaurant_order_inventory_consumptions')->insert([
            'order_id' => $order->id,
            'inventory_item_id' => $hold['inventoryItemId'],
            'quantity_consumed' => $hold['quantity'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Payment recipe reservation requires a transaction.');
        }
    }

    /** MySQL JSON may reorder keys; normalize the known shape, not amounts. */
    private function canonicalHolds(array $holds): array
    {
        return array_map(static fn (array $hold): array => [
            'inventoryItemId' => (int) $hold['inventoryItemId'],
            'quantity' => (string) $hold['quantity'],
        ], $holds);
    }
}
