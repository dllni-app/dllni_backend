<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabaseState;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

if (getenv('APP_ENV') !== 'testing' || getenv('SHAM_CASH_WP03_EPHEMERAL') !== '1'
    || getenv('SHAM_CASH_WP03_PREPARED_SCHEMA') !== '1'
    || ! getenv('SHAM_CASH_WP03_DATADIR')) {
    throw new RuntimeException('WP-04 requires the guarded disposable MySQL runner.');
}
if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '33318' || getenv('DB_DATABASE') !== 'shamcash_wp03_test'
    || getenv('DB_URL') || is_file(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
    throw new RuntimeException('WP-04 refusing non-disposable database.');
}
// Do not bootstrap Laravel before PHPUnit installs its error handlers.
$pdo = new PDO('mysql:host=127.0.0.1;port=33318;dbname=shamcash_wp03_test;charset=utf8mb4',
    (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server = $pdo->query('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir')->fetch(PDO::FETCH_OBJ);
$normalize = static fn (string $path): string => mb_strtolower(mb_rtrim(str_replace('\\', '/', $path), '/'));
if ($server->db !== 'shamcash_wp03_test' || (int) $server->port !== 33318
    || $normalize($server->datadir) !== $normalize((string) getenv('SHAM_CASH_WP03_DATADIR'))) {
    throw new RuntimeException('WP-04 MySQL server identity mismatch.');
}
$applied = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
if (! in_array('2026_11_29_180700_protect_cleaning_payment_resources', $applied, true)
    || (int) $pdo->query('SELECT COUNT(*) FROM customer_payment_checkouts')->fetchColumn() !== 0
    || (int) $pdo->query('SELECT COUNT(*) FROM cleaning_bookings')->fetchColumn() !== 0) {
    throw new RuntimeException('WP-04 requires an empty fully migrated schema.');
}
RefreshDatabaseState::$migrated = true;
// The schema-only fixture deliberately omits every source database row.
// Recreate the empty registry singleton from its original migration, not
// any real published catalog or customer data.
if ((int) $pdo->query('SELECT COUNT(*) FROM cleaning_v3_catalog_publication')->fetchColumn() === 0) {
    $pdo->exec('INSERT INTO cleaning_v3_catalog_publication (id) VALUES (1)');
}
$pdo = null;
