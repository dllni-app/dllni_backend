<?php

declare(strict_types=1);

// Local preparation only; never print credentials or customer records.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$guard = app(\Modules\Cleaning\Services\CleaningV3QaEnvironment::class);
if (!$guard->isLocalDatabase() || file_exists(base_path('bootstrap/cache/config.php'))) {
    throw new \RuntimeException('Refuse non-local or cached configuration');
}
$db = \Illuminate\Support\Facades\DB::connection();
$db->getPdo();
$identity = $db->selectOne('select database() as db, @@port as port, version() as version');
$data = [
    'database' => $identity,
    'qaSigningAvailable' => $guard->signingKey() !== null,
    'telescopeEnabled' => config('telescope.enabled') === true,
    'commercialCatalogVerified' => \Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::commercialDigest() !== null,
    'publication' => $db->table('cleaning_v3_catalog_publication')->where('id', 1)->first(),
    'catalogs' => \Modules\Cleaning\Models\CleaningV3CatalogVersion::query()->with('items.tariffRules')->get()->map(fn ($v) => [
        'id' => $v->id, 'key' => $v->version_key, 'status' => $v->status,
        'items' => $v->items->count(),
        'hourly' => $v->items->where('source_type', 'hourly_worker')->map(fn ($i) => [
            'key' => $i->item_key, 'policy' => $i->source_id,
            'rates' => $i->tariffRules->pluck('unit_price')->all(),
        ])->values(),
        'issues' => $v->status === 'draft' ? app(\Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::class)->issues($v) : [],
    ]),
    'fullBookedTimePolicies' => $db->table('cleaning_billing_policies')->where('billing_mode', 'full_booked_time')->where('is_active', true)->pluck('id'),
    'halfHourRate' => $db->table('cleaning_financial_settings')->pluck('extension_rate_per_30_minutes'),
    'counts' => [],
    'sandboxConfigured' => [],
    'paymentFlags' => [],
    'adminCount' => \App\Models\User::role(['admin', 'Super Admin'])->count(),
];
foreach (['cleaning_bookings', 'cleaning_booking_sessions', 'cleaning_booking_quotes', 'restaurant_orders', 'supermarket_orders', 'customer_payment_checkouts'] as $table) {
    if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
        $data['counts'][$table] = $db->table($table)->count();
    }
}
foreach (config('shamcash.sandbox') as $key => $value) {
    $data['sandboxConfigured'][$key] = is_string($value) && trim($value) !== '';
}
foreach (['sandbox_enabled','checkout_enabled','commerce_required','cleaning_required','refunds_enabled','reconciliation_enabled'] as $flag) {
    $data['paymentFlags'][$flag] = config('shamcash.'.$flag) === true;
}
echo json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
