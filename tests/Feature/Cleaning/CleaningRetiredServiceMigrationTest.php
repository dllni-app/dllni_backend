<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\EventBooking;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

function recreateRetiredServiceSchema(): void
{
    $root = base_path('Modules/Cleaning/database/migrations');
    foreach ([
        '2026_02_20_110001_create_cleaning_services_table.php',
        '2026_02_20_110002_create_service_pricing_table.php',
        '2026_02_20_110005_create_cleaning_booking_service_table.php',
        '2026_02_20_110008_create_event_booking_service_table.php',
    ] as $file) {
        (require $root.'/'.$file)->up();
    }
}

function retiredServiceMigration(): object
{
    return require base_path('Modules/Cleaning/database/migrations/2026_11_29_000002_retire_generic_cleaning_service_catalog.php');
}

it('archives priced service lines from both booking types before removing the retired catalog', function (): void {
    recreateRetiredServiceSchema();
    try {
        $serviceId = DB::table('cleaning_services')->insertGetId([
            'name' => 'Historical service', 'slug' => 'historical-service',
            'category' => 'cleaning', 'is_active' => false,
        ]);
        $booking = CleaningBooking::factory()->create();
        $event = EventBooking::factory()->create();
        $before = [$booking->total_price, $event->total_price];
        foreach ([
            ['cleaning_booking_service', 'cleaning_booking_id', $booking->id],
            ['event_booking_service', 'event_booking_id', $event->id],
        ] as [$table, $key, $id]) {
            DB::table($table)->insert([
                $key => $id, 'cleaning_service_id' => $serviceId,
                'quantity' => 2.5, 'unit_price' => 12.25, 'total_price' => 30.63,
            ]);
        }

        retiredServiceMigration()->up();
        $line = ['id' => $serviceId, 'name' => 'Historical service', 'quantity' => 2.5,
            'unitPrice' => '12.25', 'totalPrice' => '30.63'];
        expect($booking->fresh()->service_lines)->toBe([$line])
            ->and($event->fresh()->service_lines)->toBe([$line])
            ->and([$booking->fresh()->total_price, $event->fresh()->total_price])->toBe($before);
        foreach (['cleaning_services', 'service_pricing', 'cleaning_booking_service', 'event_booking_service'] as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }
    } finally {
        foreach (['cleaning_booking_service', 'event_booking_service', 'service_pricing', 'cleaning_services'] as $table) {
            Schema::dropIfExists($table);
        }
    }
});

it('refuses to remove a catalog that is still referenced by an immutable pricing item', function (): void {
    recreateRetiredServiceSchema();
    try {
        $version = CleaningV3CatalogVersion::query()->create(['title' => 'Referenced catalog']);
        DB::table('cleaning_v3_catalog_items')->insert([
            'catalog_version_id' => $version->id, 'item_key' => 'retired.service',
            'source_type' => 'service', 'source_id' => 1, 'label_ar' => 'Historical',
            'measurement_mode' => 'count', 'is_enabled' => true,
        ]);
        expect(fn () => retiredServiceMigration()->up())->toThrow(RuntimeException::class, 'still referenced');
        expect(Schema::hasTable('cleaning_services'))->toBeTrue()
            ->and(Schema::hasTable('service_pricing'))->toBeTrue();
    } finally {
        foreach (['cleaning_booking_service', 'event_booking_service', 'service_pricing', 'cleaning_services'] as $table) {
            Schema::dropIfExists($table);
        }
    }
});
