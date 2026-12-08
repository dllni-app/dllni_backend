<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Seeders;

use Illuminate\Database\Seeder;

/** Normal business demo entry point; never invoked for shared or QA data. */
final class DeliveryModuleDataSeeder extends Seeder
{
    public function run(): void
    {
        DeliverySeedTarget::assertFreshDemo();
        $this->call(DeliveryBusinessDemoSeeder::class);
    }
}
