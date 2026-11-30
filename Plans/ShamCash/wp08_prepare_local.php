<?php

declare(strict_types=1);

// Only the existing, explicitly identified development database is eligible.
// No real provider calls, test execution, production activation or resets.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$guard = app(\Modules\Cleaning\Services\CleaningV3QaEnvironment::class);
if (!$guard->isLocalDatabase() || file_exists(base_path('bootstrap/cache/config.php'))) {
    throw new \RuntimeException('Refuse non-local or cached configuration');
}
$db = \Illuminate\Support\Facades\DB::connection();
foreach (['sandbox_enabled','checkout_enabled','commerce_required','cleaning_required','refunds_enabled','reconciliation_enabled'] as $flag) {
    if (config('shamcash.'.$flag) === true) {
        throw new \RuntimeException('Refuse preparation with payment activation enabled');
    }
}
$action = $argv[1] ?? '';
if ($action === 'backup-migrate') {
    $dir = storage_path('app/private/wp08-preparation');
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        throw new \RuntimeException('Unable to create backup directory');
    }
    $dump = $dir.'/local-before-payment-migrations-'.date('Ymd-His').'.sql';
    if (file_exists($dump)) {
        throw new \RuntimeException('Backup file already exists');
    }
    $config = $db->getConfig();
    $bin = 'C:/laragon/bin/mysql/mysql-8.4.7-winx64/bin/mysqldump.exe';
    $process = new \Symfony\Component\Process\Process([
        $bin, '--protocol=tcp', '--host=127.0.0.1', '--port=3306',
        '--user='.$config['username'], '--single-transaction', '--skip-lock-tables',
        '--no-tablespaces', '--set-gtid-purged=OFF', '--routines', '--triggers', '--events',
        '--result-file='.$dump, 'alnadha_worker_test',
    ], base_path(), ['MYSQL_PWD' => (string) $config['password']], null, 180);
    $process->run();
    if (!$process->isSuccessful() || !is_file($dump) || filesize($dump) < 1024) {
        throw new \RuntimeException('Backup failed; no migrations applied');
    }
    $tail = file_get_contents($dump, false, null, max(0, filesize($dump)-2048));
    if (!is_string($tail) || !str_contains($tail, 'Dump completed on')) {
        throw new \RuntimeException('Backup completion marker missing; no migrations applied');
    }
    echo 'BACKUP_OK bytes='.filesize($dump).' sha256='.hash_file('sha256', $dump).' file='.basename($dump).PHP_EOL;
    $migrator = app('migrator');
    $paths = array_merge([database_path('migrations')], $migrator->paths());
    $pending = array_values(array_diff(array_keys($migrator->getMigrationFiles($paths)), $migrator->getRepository()->getRan()));
    foreach ($pending as $name) {
        if (!preg_match('/^2026_11_(?:29_180[0-7]00_|30_040000_)/', $name)) {
            throw new \RuntimeException('Unexpected pending migration; manual review required: '.$name);
        }
    }
    echo 'PENDING_PAYMENT_MIGRATIONS='.count($pending).PHP_EOL;
    $code = \Illuminate\Support\Facades\Artisan::call('migrate', ['--no-interaction'=>true]);
    echo \Illuminate\Support\Facades\Artisan::output();
    if ($code !== 0) {
        throw new \RuntimeException('Migration command failed');
    }
    echo 'MIGRATION_EXIT=0'.PHP_EOL;
    exit(0);
}
if ($action !== 'publish-demo') {
    throw new \RuntimeException('Expected backup-migrate or publish-demo');
}
// No published QA fixture or signed QA quote may be invalidated by switching
// this development environment to the regular catalog path.
if ($db->table('cleaning_v3_catalog_versions')->where('version_key', $guard::CATALOG_KEY)->exists()
    || $db->table('cleaning_booking_quotes')->exists()
    || $db->table('customer_payment_checkouts')->exists()
    || $db->table('cleaning_v3_catalog_publication')->whereNotNull('catalog_version_id')->exists()) {
    throw new \RuntimeException('Existing publication/payment history requires review; no switch performed');
}
$admins = \App\Models\User::role(['admin', 'Super Admin'])->where('is_active', true)->get();
if ($admins->count() !== 1) {
    throw new \RuntimeException('Expected one active local administrative account');
}
\Illuminate\Support\Facades\Auth::setUser($admins->sole());
config(['cleaning_v3_catalog.qa_enabled' => false]);
$version = $db->transaction(function () {
    $draft = \Modules\Cleaning\Models\CleaningV3CatalogVersion::query()
        ->where('version_key', 'a1aad1a0-0000-4000-8000-000000000004')->lockForUpdate()->firstOrFail();
    $draft->assertEditable();
    app(\Modules\Cleaning\Database\Seeders\CleaningCatalogScenarioSeeder::class)->seedV3MaterialsReviewDraft();
    $draft->refresh();
    $hourly = $draft->items()->where('source_type', 'hourly_worker')->where('is_enabled', true)->sole();
    $rate = \App\Models\CleaningFinancialSetting::query()->sole()->extension_rate_per_30_minutes;
    $expected = bcmul((string) $rate, '2', 2);
    $rule = $hourly->tariffRules()->where('is_enabled', true)->sole();
    if (bccomp((string) $rule->unit_price, $expected, 2) !== 0 || bccomp($expected,'0.00',2) <= 0) {
        throw new \RuntimeException('Local demo tariff must match the existing configured timed rate');
    }
    $publisher = app(\Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::class);
    if ($publisher->issues($draft) !== []) {
        throw new \RuntimeException('Draft validation failed: '.implode(', ', $publisher->issues($draft)));
    }
    // Explicitly distinguish this approved local testing tariff from commercial approval.
    $draft->update(['notes' => $draft->notes.' Published for local WP-08 testing only; hourly test rate derived from existing settings, not a production approval.']);
    $digest = app(\Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService::class)->fingerprint($draft);
    $published = $publisher->publish($draft, $digest);
    if (!hash_equals($published->published_digest, (string) $publisher->commercialDigest())) {
        throw new \RuntimeException('Published digest verification failed');
    }
    echo 'LOCAL_HOURLY_RATE_SYP='.$expected.PHP_EOL;
    return $published;
}, 3);
// Keep all provider/collection/refund flags false. The local test operator
// supplies official values directly, outside logs and source control.
$path = base_path('.env');
$original = file_get_contents($path);
if (!is_string($original)) {
    throw new \RuntimeException('Environment file unavailable; published catalog requires manual local mode switch');
}
$updated = $original;
$settings = [
    'TELESCOPE_ENABLED' => 'false',
    'CLEANING_V3_QA_ENABLED' => 'false',
    'CLEANING_V3_INDEPENDENT_DAILY_BOOKINGS_ENABLED' => 'true',
    'SHAM_CASH_SANDBOX_ENABLED' => 'false',
    'SHAM_CASH_CHECKOUT_ENABLED' => 'false',
    'SHAM_CASH_COMMERCE_REQUIRED' => 'false',
    'SHAM_CASH_CLEANING_REQUIRED' => 'false',
    'SHAM_CASH_REFUNDS_ENABLED' => 'false',
    'SHAM_CASH_RECONCILIATION_ENABLED' => 'false',
];
foreach ($settings as $key => $value) {
    $line = $key.'='.$value;
    $pattern = '/^'.preg_quote($key,'/').'=.*$/m';
    if (preg_match($pattern, $updated)) {
        $updated = preg_replace($pattern, $line, $updated);
    } else {
        $updated = rtrim($updated).PHP_EOL.$line.PHP_EOL;
    }
}
foreach (['BASE_URL','API_HOST','AGENT_KEY','ENCRYPTION_KEY','PAYMENT_HOST','CALLBACK_URL','REDIRECT_URL'] as $suffix) {
    $key = 'SHAM_CASH_SANDBOX_'.$suffix;
    if (!preg_match('/^'.preg_quote($key,'/').'=/m', $updated)) {
        $updated = rtrim($updated).PHP_EOL.$key.'='.PHP_EOL;
    }
}
if (file_put_contents($path, $updated, LOCK_EX) !== strlen($updated)) {
    throw new \RuntimeException('Local environment write failed; publication succeeded');
}
echo 'LOCAL_PUBLICATION_ID='.$version->id.' DIGEST='.$version->published_digest.PHP_EOL;
echo 'SANDBOX_CONFIG_SLOTS_READY; ALL_PAYMENT_FLAGS_FALSE'.PHP_EOL;
