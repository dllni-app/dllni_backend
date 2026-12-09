<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;
use RuntimeException;

/**
 * Console-only, non-production scope for named legacy demo orders.
 * Never creates payment evidence or changes the mandatory payment configuration.
 */
final class CommerceDemoOrder
{
    /** @var array{class: class-string<Order|SmOrder>, number: string}|null */
    private static ?array $target = null;

    /**
     * @template T of Order|SmOrder
     * @param class-string<T> $model
     * @return T
     */
    public static function upsert(string $model, array $identity, array $attributes): Order|SmOrder
    {
        $number = $identity['order_number'];
        self::assertTarget($model, $number);

        return DB::transaction(function () use ($model, $number, $attributes) {
            $order = $model::query()->where('order_number', $number)->lockForUpdate()->first()
                ?? new $model(['order_number' => $number]);
            if ($order->payment_checkout_id !== null || array_key_exists('payment_checkout_id', $attributes)
                || array_key_exists('order_number', $attributes)) {
                throw new RuntimeException('Demo fixtures must not overwrite payment-linked orders or identities.');
            }

            return self::within($model, $number, function () use ($order, $attributes) {
                $order->fill($attributes)->save();

                return $order;
            });
        });
    }

    /**
     * @template T of Order|SmOrder
     * @param class-string<T> $model
     * @param Closure(): T $writer
     * @return T
     */
    public static function within(string $model, string $number, Closure $writer): Order|SmOrder
    {
        self::assertTarget($model, $number);
        if (self::$target !== null) {
            throw new RuntimeException('Nested commerce demo order scope is not allowed.');
        }

        self::$target = ['class' => $model, 'number' => $number];
        try {
            return $writer();
        } finally {
            self::$target = null;
        }
    }

    public static function permitsCreation(Order|SmOrder $order): bool
    {
        return self::$target !== null
            && self::allowedEnvironment()
            && $order::class === self::$target['class']
            && $order->order_number === self::$target['number']
            && $order->payment_checkout_id === null;
    }

    private static function assertTarget(string $model, string $number): void
    {
        $pattern = match ($model) {
            Order::class => '/^(?:SR-\d+-100[1-4]|RST-\d+-\d{3}|USR-REST-\d+-001|RST-DLV-MANDOUB-(?:ACTIVE|COMPLETED|CANCELLED|OFFER))$/D',
            SmOrder::class => '/^(?:SM-\d+-\d{3}|USR-SM-\d+-001)$/D',
            default => null,
        };
        if (! self::allowedEnvironment() || $pattern === null || ! preg_match($pattern, $number)) {
            throw new RuntimeException('Commerce demo orders require a named non-production console fixture.');
        }
    }

    private static function allowedEnvironment(): bool
    {
        return app()->runningInConsole()
            && ! app()->environment('production')
            && config('app.env') !== 'production';
    }
}
