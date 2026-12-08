<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost'], true)
    || DB::selectOne('SELECT DATABASE() AS db')->db !== 'alnadha_worker_test') {
    throw new RuntimeException('Schema rehearsal requires the explicitly approved current local test database.');
}

$paths = [
    'database/migrations/2026_12_05_210000_add_delivery_incident_attribution_to_disputes.php',
    'Modules/Delivery/database/migrations/2026_12_05_210100_add_settlement_intent_to_delivery_financial_transactions.php',
    'Modules/Delivery/database/migrations/2026_12_05_210200_add_settlement_evidence_to_delivery_financial_transactions.php',
    'Modules/Delivery/database/migrations/2026_12_05_210300_add_platform_dispatch_pause_to_delivery_companies.php',
];
$names = array_map(fn ($p) => pathinfo($p, PATHINFO_FILENAME), $paths);
$added = [
    'disputes' => ['delivery_incident_company_id', 'delivery_incident_driver_id', 'delivery_incident_assignment_id'],
    'delivery_financial_transactions' => ['settlement_intent', 'settlement_evidence_reference', 'settlement_evidence_key'],
    'delivery_companies' => ['platform_dispatch_paused_at', 'platform_dispatch_pause_reason'],
];
foreach ($paths as $path) {
    if (! is_file(base_path($path))) {
        throw new RuntimeException('Migration missing: '.$path);
    }
}
if (DB::table('migrations')->whereIn('migration', $names)->exists()) {
    throw new RuntimeException('Rehearsal only runs before the four new migrations have been applied.');
}
$original = [];
foreach ($added as $table => $columns) {
    foreach ($columns as $column) {
        if (Schema::hasColumn($table, $column)) {
            throw new RuntimeException('Unexpected preexisting new column: '.$table.'.'.$column);
        }
    }
    $original[$table] = Schema::getColumnListing($table);
}
$snapshot = static function () use ($original): array {
    $result = [];
    foreach ($original as $table => $columns) {
        $hash = hash_init('sha256');
        $count = 0;
        foreach (DB::table($table)->select($columns)->orderBy('id')->cursor() as $row) {
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR)."\n");
            $count++;
        }
        $result[$table] = ['count' => $count, 'sha256' => hash_final($hash)];
    }
    return $result;
};
$before = $snapshot();
$run = static function (string $command, array $options) use ($kernel): void {
    $exit = $kernel->call($command, $options);
    echo $kernel->output();
    if ($exit !== 0) {
        throw new RuntimeException($command.' failed: '.$exit);
    }
};
$check = static function (bool $up) use ($added, $snapshot, $before): void {
    if ($snapshot() !== $before) {
        throw new RuntimeException('Historical row fingerprint mismatch; stop further schema changes.');
    }
    foreach ($added as $table => $columns) {
        foreach ($columns as $column) {
            if (Schema::hasColumn($table, $column) !== $up) {
                throw new RuntimeException('Unexpected column state: '.$table.'.'.$column);
            }
            if ($up && DB::table($table)->whereNotNull($column)->exists()) {
                throw new RuntimeException('New evidence exists; refusing rollback of populated columns.');
            }
        }
    }
};
$run('migrate', ['--force' => true, '--path' => $paths]);
$check(true);
$lastBatch = DB::table('migrations')->max('batch');
$batchNames = DB::table('migrations')->where('batch', $lastBatch)->pluck('migration')->sort()->values()->all();
$expected = collect($names)->sort()->values()->all();
if ($batchNames !== $expected) {
    throw new RuntimeException('Last batch is not precisely the four approved migrations; refusing rollback.');
}
$run('migrate:rollback', ['--force' => true, '--path' => $paths]);
$check(false);
$run('migrate', ['--force' => true, '--path' => $paths]);
$check(true);
echo json_encode(['result' => 'PASS', 'schema' => 'alnadha_worker_test', 'historical_rows' => array_map(fn ($r) => $r['count'], $before),
    'unchanged_original_row_hashes' => true, 'up_rollback_up' => true], JSON_THROW_ON_ERROR).PHP_EOL;
