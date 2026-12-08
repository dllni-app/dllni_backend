<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;

/**
 * @extends Factory<DeliveryOrder>
 */
final class DeliveryOrderFactory extends Factory
{
    protected $model = DeliveryOrder::class;

    public function definition(): array
    {
        return [
            'company_id' => DeliveryCompany::factory(),
            'driver_id' => null,
            'order_number' => 'DEL-'.mb_strtoupper(Str::random(8)).'-'.random_int(1000, 9999),
            'customer_name' => fake()->name(),
            'customer_phone' => fake()->phoneNumber(),
            'customer_notes' => null,
            'pickup_address' => fake()->streetAddress(),
            'pickup_latitude' => fake()->latitude(33.4, 33.6),
            'pickup_longitude' => fake()->longitude(36.2, 36.4),
            'dropoff_address' => fake()->streetAddress(),
            'dropoff_latitude' => fake()->latitude(33.4, 33.6),
            'dropoff_longitude' => fake()->longitude(36.2, 36.4),
            'distance_km' => fake()->randomFloat(2, 1, 15),
            'delivery_fee' => fake()->randomFloat(2, 5000, 25000),
            'currency' => 'SYP',
            'status' => DeliveryOrderStatus::New->value,
            'source_type' => 'restaurant_order',
            'source_id' => function (array $attributes): ?int {
                if ($attributes['source_type'] !== 'restaurant_order') {
                    return null;
                }
                $status = match ($attributes['status']) {
                    'new', 'waiting_merchant_ready' => 'pending',
                    'picked_up', 'returning_to_merchant' => 'picked_up',
                    'delivered', 'completed' => 'completed',
                    'cancelled', 'rejected', 'returned_to_merchant' => 'cancelled',
                    default => 'ready_for_pickup',
                };
                $source = \Modules\Resturants\Models\Order::factory()->create([
                    'user_id' => is_numeric($attributes['created_by_user_id'] ?? null)
                        ? (int) $attributes['created_by_user_id'] : \App\Models\User::factory(),
                    'order_type' => 'delivery',
                    'status' => $status,
                    'picked_up_at' => $attributes['picked_up_at'] ?? null,
                    'ready_for_pickup_at' => $attributes['merchant_ready_at'] ?? null,
                    'completed_at' => $attributes['completed_at'] ?? null,
                    'cancelled_at' => $attributes['cancelled_at'] ?? null,
                ]);
                return (int) $source->id;
            },
            'created_by_user_id' => fn (array $attributes): ?int => match ($attributes['source_type']) {
                'restaurant_order' => \Modules\Resturants\Models\Order::query()->whereKey($attributes['source_id'])->value('user_id'),
                'supermarket_order' => \Modules\Supermarket\Models\SmOrder::query()->whereKey($attributes['source_id'])->value('customer_id'),
                default => null,
            },
        ];
    }
}
