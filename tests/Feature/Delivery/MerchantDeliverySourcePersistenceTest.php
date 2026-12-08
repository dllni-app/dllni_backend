<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;

uses(RefreshDatabase::class);

it('rejects malformed new model writes and preserves the merchant identity', function (): void {
    $source = Order::factory()->create(['order_type' => 'delivery']);
    $delivery = DeliveryOrder::factory()->create([
        'source_type' => 'restaurant_order',
        'source_id' => $source->id,
        'created_by_user_id' => $source->user_id,
    ]);
    expect(fn () => DeliveryOrder::factory()->create(['source_type' => null, 'source_id' => null]))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => DeliveryOrder::factory()->create(['source_type' => 'restaurant_order', 'source_id' => 999999999]))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $delivery->update(['source_id' => 999999999]))
        ->toThrow(InvalidArgumentException::class);
    expect($delivery->fresh()->source_id)->toBe($source->id);
});

it('enforces the allowed source pair below the model layer on a fresh schema', function (): void {
    $delivery = DeliveryOrder::factory()->create();
    expect(fn () => DB::table('delivery_orders')->where('id', $delivery->id)->update(['source_type' => null]))
        ->toThrow(QueryException::class);
    expect(fn () => DB::table('delivery_orders')->where('id', $delivery->id)->update(['source_id' => null]))
        ->toThrow(QueryException::class);
    expect(fn () => DB::table('delivery_orders')->where('id', $delivery->id)->update(['source_type' => 'unsupported']))
        ->toThrow(QueryException::class);
});
