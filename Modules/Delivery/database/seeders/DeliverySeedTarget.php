<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Seeders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;
use RuntimeException;

/** Seeder-only isolation. This does not alter runtime delivery/payment policy. */
final class DeliverySeedTarget
{
    public const DEMO_DATABASE = 'alnadha_delivery_demo';

    public static function isDemo(): bool
    {
        $db = DB::connection();
        return app()->environment('local')
            && $db->getDriverName() === 'mysql'
            && in_array((string) $db->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)
            && $db->getDatabaseName() === self::DEMO_DATABASE
            && $db->selectOne('SELECT DATABASE() AS db')->db === self::DEMO_DATABASE;
    }

    public static function assertDemo(): void
    {
        if (! self::isDemo()) {
            throw new RuntimeException('Delivery business demo seeding requires the dedicated local delivery demo database.');
        }
    }

    public static function assertFreshDemo(): void
    {
        self::assertDemo();
        if ((Schema::hasTable('delivery_companies') && DeliveryCompany::query()->exists())
            || (Schema::hasTable('delivery_orders') && DeliveryOrder::query()->exists())
            || (Schema::hasTable('users') && DB::table('users')->where('email', 'like', 'delivery-demo-%@example.invalid')->exists())) {
            throw new RuntimeException('Delivery demo already contains data. Refusing to overwrite business or historical records.');
        }
    }

    public static function assertQa(): void
    {
        $db = DB::connection();
        if (app()->environment('testing') && $db->getDriverName() === 'sqlite'
            && $db->getDatabaseName() === ':memory:') {
            return;
        }
        if (app()->environment('testing', 'local') && $db->getDriverName() === 'mysql'
            && in_array((string) $db->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)
            && $db->getDatabaseName() === 'dllni_admin_delivery_qa_20261205'
            && $db->selectOne('SELECT DATABASE() AS db')->db === 'dllni_admin_delivery_qa_20261205') {
            return;
        }
        throw new RuntimeException('Delivery QA seeding requires an isolated local testing database.');
    }
}
