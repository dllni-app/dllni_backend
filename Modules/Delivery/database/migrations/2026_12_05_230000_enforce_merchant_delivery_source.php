<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;

return new class extends Migration
{
    public function up(): void
    {
        // Do not manufacture merchant links, rewrite custody or discard history.
        $invalid = DB::table('delivery_orders')->where(function ($query): void {
            $query->whereNull('source_type')->orWhereNull('source_id')
                ->orWhere('source_id', '<=', 0)
                ->orWhereNotIn('source_type', ['restaurant_order', 'supermarket_order']);
        })->count();
        foreach (['restaurant_order' => new Order(), 'supermarket_order' => new SmOrder()] as $type => $model) {
            $table = $model->getTable();
            $owner = $type === 'restaurant_order' ? 'user_id' : 'customer_id';
            $invalid += DB::table('delivery_orders as d')->where('d.source_type', $type)
                ->whereNotExists(function ($query) use ($table, $owner, $type): void {
                    $query->selectRaw('1')->from($table.' as source')
                        ->whereColumn('source.id', 'd.source_id')
                        ->where(function ($match) use ($owner): void {
                            $match->whereNull('d.created_by_user_id')->orWhereColumn('source.'.$owner, 'd.created_by_user_id');
                        });
                    if ($type === 'restaurant_order') {
                        $query->where('source.order_type', 'delivery');
                    }
                })->count();
        }
        if ($invalid !== 0) {
            throw new RuntimeException('Merchant delivery source constraint blocked: '.$invalid.' historical source violations require approved remediation. No records changed.');
        }

        $predicate = "source_type IS NOT NULL AND source_type IN ('restaurant_order', 'supermarket_order') AND source_id IS NOT NULL AND source_id > 0";
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE delivery_orders ADD CONSTRAINT delivery_orders_merchant_source_check CHECK ($predicate)");
            return;
        }
        if ($driver === 'sqlite') {
            $newPredicate = str_replace(['source_type', 'source_id'], ['NEW.source_type', 'NEW.source_id'], $predicate);
            DB::unprepared("CREATE TRIGGER delivery_orders_merchant_source_insert BEFORE INSERT ON delivery_orders WHEN NOT ($newPredicate) BEGIN SELECT RAISE(ABORT, 'Merchant delivery source required'); END");
            DB::unprepared("CREATE TRIGGER delivery_orders_merchant_source_update BEFORE UPDATE OF source_type, source_id ON delivery_orders WHEN NOT ($newPredicate) BEGIN SELECT RAISE(ABORT, 'Merchant delivery source required'); END");
            return;
        }
        throw new RuntimeException('Unsupported delivery source constraint database driver: '.$driver);
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS delivery_orders_merchant_source_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS delivery_orders_merchant_source_update');
        } elseif ($driver === 'mariadb' || ($driver === 'mysql' && str_contains(strtolower(DB::selectOne('SELECT VERSION() AS version')->version), 'mariadb'))) {
            DB::statement('ALTER TABLE delivery_orders DROP CONSTRAINT delivery_orders_merchant_source_check');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE delivery_orders DROP CHECK delivery_orders_merchant_source_check');
        }
    }
};
