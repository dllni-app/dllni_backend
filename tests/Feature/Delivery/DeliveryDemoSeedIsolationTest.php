<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Delivery\Database\Seeders\DeliveryBusinessDemoLoginUpgradeSeeder;
use Modules\Delivery\Database\Seeders\DeliveryBusinessDemoSeeder;
use Modules\Delivery\Database\Seeders\DeliveryDemoCheckout;
use Modules\Delivery\Database\Seeders\DeliveryModuleDataSeeder;
use Modules\Delivery\Database\Seeders\DeliverySeedTarget;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Supermarket\Database\Seeders\SmStoreSeeder;
use Modules\Supermarket\Models\SmStore;

uses(RefreshDatabase::class);

it('does not accept a test database as a normal delivery demo database', function (): void {
    expect(DeliverySeedTarget::isDemo())->toBeFalse();
    expect(fn () => app(DeliveryModuleDataSeeder::class)->run())->toThrow(RuntimeException::class);
    expect(fn () => app(DeliveryBusinessDemoSeeder::class)->run())->toThrow(RuntimeException::class);
    expect(fn () => app(DeliveryBusinessDemoLoginUpgradeSeeder::class)->run())->toThrow(RuntimeException::class);
    expect(fn () => app(DeliveryDemoCheckout::class)->run(fn () => throw new LogicException('must not execute')))
        ->toThrow(RuntimeException::class);
    expect(fn () => app(SmStoreSeeder::class)->ensureDeliveryDemoStore())->toThrow(RuntimeException::class);
    expect(DeliveryCompany::count())->toBe(0)
        ->and(DeliveryOrder::count())->toBe(0)
        ->and(SmStore::where('slug', SmStoreSeeder::DELIVERY_DEMO_STORE_SLUG)->exists())->toBeFalse();
});
