<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Never invalidate an immutable catalog or silently substitute a different
        // tariff source. Resolve any remaining references before this deployment.
        if (DB::table('cleaning_v3_catalog_items')->where('source_type', 'service')->exists()) {
            throw new RuntimeException('Retired cleaning services are still referenced by V3 catalog items.');
        }

        foreach ([
            ['cleaning_bookings', 'cleaning_booking_service', 'cleaning_booking_id'],
            ['event_bookings', 'event_booking_service', 'event_booking_id'],
        ] as [$bookings, $pivot, $key]) {
            if (! Schema::hasColumn($bookings, 'service_lines')) {
                Schema::table($bookings, function (Blueprint $table): void {
                    $table->json('service_lines')->nullable();
                });
            }
            if (! Schema::hasTable($pivot)) {
                continue;
            }

            DB::transaction(function () use ($bookings, $pivot, $key): void {
                $ids = DB::table($pivot)->select($key)->distinct()->orderBy($key)->pluck($key);
                foreach ($ids as $id) {
                    $lines = DB::table($pivot.' as p')
                        ->join('cleaning_services as s', 's.id', '=', 'p.cleaning_service_id')
                        ->where('p.'.$key, $id)->orderBy('p.id')
                        ->get(['s.id', 's.name', 'p.quantity', 'p.unit_price', 'p.total_price']);
                    if ($lines->count() !== DB::table($pivot)->where($key, $id)->count()) {
                        throw new RuntimeException('Cannot retire orphaned service lines.');
                    }
                    $snapshot = $lines->map(static fn ($line): array => [
                        'id' => (int) $line->id,
                        'name' => (string) $line->name,
                        'quantity' => (float) $line->quantity,
                        'unitPrice' => number_format((float) $line->unit_price, 2, '.', ''),
                        'totalPrice' => number_format((float) $line->total_price, 2, '.', ''),
                    ])->all();
                    $updated = DB::table($bookings)->where('id', $id)
                        ->update(['service_lines' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
                    if ($updated !== 1 && ! DB::table($bookings)->where('id', $id)->exists()) {
                        throw new RuntimeException('Cannot archive a missing booking.');
                    }
                }
            });
        }

        // All booked values have been captured on their original records.
        // No price recalculation, settlement or deletion of bookings takes place.
        Schema::dropIfExists('cleaning_booking_service');
        Schema::dropIfExists('event_booking_service');
        Schema::dropIfExists('service_pricing');
        Schema::dropIfExists('cleaning_services');
    }

    public function down(): void
    {
        throw new RuntimeException('Retired service catalog removal is forward-only; restore a pre-migration backup to roll back.');
    }
};
