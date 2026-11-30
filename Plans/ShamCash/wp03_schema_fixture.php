<?php

declare(strict_types=1);

// Only schema definitions and migration names/batches are exported. No
// customer, account, order, payment, or other application rows are copied.
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || count($argv) !== 3 || config('database.default') !== 'mysql') {
    exit(2);
}
[$script, $mode, $file] = $argv;
$cfg = config('database.connections.mysql');
$normalize = static fn (string $path): string => mb_strtolower(mb_rtrim(str_replace('\\', '/', $path), '/'));
if (! in_array($cfg['host'] ?? null, ['localhost', '127.0.0.1', '::1'], true) || ! empty($cfg['url'])) {
    exit(2);
}
if ($mode === 'export' && (! $app->environment('local') || ($cfg['database'] ?? null) !== 'alnadha_worker_test')) {
    exit(2);
}
if ($mode === 'import' && (! $app->environment('testing') || getenv('SHAM_CASH_WP03_EPHEMERAL') !== '1'
    || ($cfg['database'] ?? null) !== 'shamcash_wp03_test' || (int) ($cfg['port'] ?? 0) !== 33318)) {
    exit(2);
}
if (! in_array($mode, ['export', 'import'], true)) {
    exit(2);
}
$identity = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir');
if ($mode === 'export') {
    if (! $app->environment('local') || ($cfg['database'] ?? null) !== 'alnadha_worker_test'
        || $identity->db !== 'alnadha_worker_test' || (int) $identity->port !== 3306) {
        exit(2);
    }
    DB::statement('SET TRANSACTION READ ONLY');
    DB::beginTransaction();
    try {
        $unsupported = DB::selectOne("SELECT
            (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type <> 'BASE TABLE') +
            (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()) +
            (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()) +
            (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = DATABASE()) AS total");
        if ((int) $unsupported->total !== 0) {
            throw new RuntimeException('Baseline has non-table schema objects; refuse incomplete fixture.');
        }
        $crossSchema = DB::selectOne('SELECT COUNT(*) AS total FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_schema IS NOT NULL AND referenced_table_schema <> DATABASE()');
        if ((int) $crossSchema->total !== 0) {
            throw new RuntimeException('Baseline has cross-schema references; refuse unsafe fixture.');
        }
        $tables = DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name");
        $definitions = [];
        foreach ($tables as $table) {
            $name = $table->TABLE_NAME ?? $table->table_name;
            if (! preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                throw new RuntimeException('Unexpected table name.');
            }
            $row = (array) DB::selectOne("SHOW CREATE TABLE \x60{$name}\x60");
            $ddl = array_values($row)[1];
            $definitions[$name] = preg_replace('/\bAUTO_INCREMENT=\d+\b/', 'AUTO_INCREMENT=1', $ddl);
        }
        $migrations = DB::table('migrations')->orderBy('id')->get(['migration', 'batch'])->all();
        $fixture = ['source' => 'alnadha_worker_test', 'tables' => $definitions, 'migrations' => $migrations];
        if (file_put_contents($file, json_encode($fixture, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write temporary fixture.');
        }
        echo 'Exported '.count($definitions).' table definitions and '.count($migrations)." migration records; no business rows.\n";
    } finally {
        DB::rollBack();
    }
    exit(0);
}
if ($mode !== 'import' || ! $app->environment('testing')
    || getenv('SHAM_CASH_WP03_EPHEMERAL') !== '1'
    || ($cfg['database'] ?? null) !== 'shamcash_wp03_test'
    || $identity->db !== 'shamcash_wp03_test' || (int) $identity->port !== 33318
    || $normalize($identity->datadir) !== $normalize((string) getenv('SHAM_CASH_WP03_DATADIR'))) {
    exit(2);
}
if ((int) DB::selectOne('SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE()')->total !== 0) {
    throw new RuntimeException('Import requires an empty disposable schema.');
}
$fixture = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
if ($fixture['source'] !== 'alnadha_worker_test') {
    exit(2);
}
DB::statement('SET FOREIGN_KEY_CHECKS=0');
try {
    foreach ($fixture['tables'] as $name => $ddl) {
        if (! preg_match('/^[a-zA-Z0-9_]+$/D', $name) || ! str_starts_with($ddl, "CREATE TABLE \x60{$name}\x60 (")) {
            throw new RuntimeException('Unexpected fixture statement.');
        }
        DB::unprepared($ddl);
    }
    foreach (array_chunk($fixture['migrations'], 100) as $batch) {
        DB::table('migrations')->insert($batch);
    }
} finally {
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
}
echo 'Imported '.count($fixture['tables']).' empty table definitions and '.count($fixture['migrations'])." migration records.\n";
