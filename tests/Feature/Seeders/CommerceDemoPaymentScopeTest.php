<?php

declare(strict_types=1);

use App\Services\Payments\OperationalCustomerPayment;
use Database\Seeders\Support\CommerceDemoOrder;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;
use Modules\User\Services\CommercePaymentAdmission;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

it('creates only named console fixtures without disabling mandatory commerce payment', function (): void {
    config(['shamcash.commerce_required' => true]);
    foreach ([Order::class => 'RST-987-001', SmOrder::class => 'SM-987-001'] as $model => $number) {
        $fixture = $model::factory()->make(['order_number' => $number]);
        $attributes = $fixture->getAttributes();
        unset($attributes['order_number'], $attributes['payment_checkout_id']);
        $order = CommerceDemoOrder::upsert($model, ['order_number' => $number], $attributes);
        $again = CommerceDemoOrder::upsert($model, ['order_number' => $number], $attributes);

        expect($again->id)->toBe($order->id)
            ->and($order->payment_checkout_id)->toBeNull()
            ->and(OperationalCustomerPayment::merchant($order)['status'])->toBe('unknown')
            ->and(config('shamcash.commerce_required'))->toBeTrue();

        expect(fn () => app(CommercePaymentAdmission::class)->assertCreation(new $model(['order_number' => $number])))
            ->toThrow(ConflictHttpException::class, 'PAYMENT_REQUIRED');
    }
});

it('rejects arbitrary orders and payment identities and always unwinds the scope', function (): void {
    config(['shamcash.commerce_required' => true]);
    $number = 'RST-987-001';
    expect(fn () => CommerceDemoOrder::within(Order::class, 'CUSTOMER-ORDER', fn () => new Order))
        ->toThrow(RuntimeException::class);
    expect(fn () => CommerceDemoOrder::upsert(Order::class, ['order_number' => $number], ['payment_checkout_id' => 'fake']))
        ->toThrow(RuntimeException::class);

    expect(fn () => CommerceDemoOrder::within(Order::class, $number, function () use ($number): Order {
        $fixture = new Order(['order_number' => $number]);
        expect(CommerceDemoOrder::permitsCreation($fixture))->toBeTrue()
            ->and(CommerceDemoOrder::permitsCreation(new Order(['order_number' => 'RST-987-002'])))->toBeFalse()
            ->and(CommerceDemoOrder::permitsCreation(new SmOrder(['order_number' => $number])))->toBeFalse();
        $fixture->forceFill(['payment_checkout_id' => 'fake']);
        expect(CommerceDemoOrder::permitsCreation($fixture))->toBeFalse();

        throw new RuntimeException('scope exception');
    }))->toThrow(RuntimeException::class, 'scope exception');

    expect(CommerceDemoOrder::permitsCreation(new Order(['order_number' => $number])))->toBeFalse()
        ->and(config('shamcash.commerce_required'))->toBeTrue();

    config(['app.env' => 'production']);
    expect(fn () => CommerceDemoOrder::within(Order::class, $number, fn () => new Order))
        ->toThrow(RuntimeException::class);
    config(['app.env' => 'testing']);
});
