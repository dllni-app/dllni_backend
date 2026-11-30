<?php

declare(strict_types=1);

// WP-00 evidence only. CLI, local MySQL, aggregate SELECTs. No provider calls,
// no credentials, identifiers, addresses, proof references or personal data.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$connection = config('database.default');
$db = config('database.connections.'.$connection);
if (in_array('--inspect-config', $argv, true)) {
    echo json_encode([
        'environment' => $app->environment(),
        'connection' => $connection,
        'loopback' => in_array($db['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true),
        'local_database' => in_array($db['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true) ? ($db['database'] ?? null) : null,
        'database_url_present' => ! empty($db['url']),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}
$routesOnly = in_array('--routes-only', $argv, true);
if (! $routesOnly && (! $app->environment('local') || $connection !== 'mysql'
    || ! in_array($db['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)
    || ($db['database'] ?? null) !== 'alnadha_worker_test'
    || ! empty($db['url']))) {
    fwrite(STDERR, "BLOCKED: expected explicit local alnadha_worker_test MySQL connection; no queries executed.\n");
    exit(2);
}
$routes = [];
foreach ($app['router']->getRoutes() as $route) {
    $uri = $route->uri();
    $action = $route->getActionName();
    if (preg_match('~(?:/(?:orders|restaurant-orders|supermarket-orders|sm-orders|cleaning-bookings|group-orders|checkout|cash-accounting|funding-reservation|live-extensions|v3/bookings|v3/quotes|v3/confirmations|payments)(?:/|$))~i', $uri)
        && (array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods())
            || str_contains($uri, 'cash-accounting')
            || str_contains($uri, 'confirmation'))) {
        $routes[] = [
            'method' => implode('|', $route->methods()),
            'uri' => $uri,
            'action' => $action,
            'middleware' => $route->gatherMiddleware(),
        ];
    }
}
if ($routesOnly) {
    $evidence = [
        'scope' => 'route inventory only; no database queries',
        'database_inventory' => 'not run',
        'routes' => $routes,
    ];
    if (in_array('--write-evidence', $argv, true)
        && file_put_contents(__DIR__.'/WP00_ROUTE_EVIDENCE.json',
            json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL) === false) {
        exit(3);
    }
    echo 'Matched routes: '.count($routes).PHP_EOL;
    exit(0);
}
try {
    $identity = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version');
    if ($identity->db !== 'alnadha_worker_test' || (int) $identity->port !== 3306) {
        fwrite(STDERR, "BLOCKED: connected schema differs from the local test schema.\n");
        exit(2);
    }
} catch (Illuminate\Database\QueryException) {
    fwrite(STDERR, "BLOCKED: local MySQL connection unavailable; no inventory captured.\n");
    exit(2);
}

$tables = [
    'migrations', 'orders', 'sm_orders', 'restaurant_group_orders', 'restaurant_recurring_orders', 'sm_recurring_orders',
    'cleaning_bookings', 'cleaning_booking_sessions', 'cleaning_booking_quotes', 'cleaning_quote_bookings',
    'commerce_checkout_quotes', 'commerce_checkout_receipts', 'cleaning_v3_cash_movements',
    'cleaning_v3_supervisor_cash_accounts', 'cleaning_v3_supervisor_cash_earnings',
    'cleaning_platform_funding_sources', 'cleaning_visit_funding_reservations',
    'delivery_orders', 'delivery_financial_accounts', 'delivery_financial_transactions', 'platform_coupon_redemptions',
    'cleaning_deposit_transactions', 'jobs', 'failed_jobs',
    'customer_payment_checkouts', 'customer_payment_attempts', 'customer_payment_events',
    'customer_payment_allocations', 'customer_payment_refunds', 'commerce_payment_resource_refs',
];
// Enforce a read-only database transaction independently of the audit code.
DB::statement('SET TRANSACTION READ ONLY');
DB::beginTransaction();
try {
    $inventory = [];
    foreach ($tables as $table) {
        if (! Schema::hasTable($table)) {
            $inventory[$table] = ['exists' => false];

            continue;
        }
        $inventory[$table] = ['exists' => true, 'rows' => DB::table($table)->count()];
        foreach (['status', 'state', 'payment_status', 'kind', 'booking_kind', 'source_type'] as $column) {
            if (Schema::hasColumn($table, $column)) {
                $inventory[$table][$column] = DB::table($table)->select($column)->selectRaw('COUNT(*) AS rows_count')
                    ->groupBy($column)->orderBy($column)->get()->all();
            }
        }
    }
    if (Schema::hasTable('cleaning_v3_cash_movements')) {
        $inventory['cleaning_v3_cash_movements']['by_kind_status_currency'] = DB::table('cleaning_v3_cash_movements')
            ->select('kind', 'status', 'currency')->selectRaw('COUNT(*) AS rows_count, SUM(amount) AS total')
            ->groupBy('kind', 'status', 'currency')->get()->all();
    }
    if (Schema::hasTable('cleaning_v3_supervisor_cash_accounts') && Schema::hasColumn('cleaning_v3_supervisor_cash_accounts', 'received_at')) {
        $inventory['cleaning_v3_supervisor_cash_accounts']['company_receipt_pending'] = DB::table('cleaning_v3_supervisor_cash_accounts')->whereNull('received_at')->count();
        $inventory['cleaning_v3_supervisor_cash_accounts']['pending_company_amount'] = DB::table('cleaning_v3_supervisor_cash_accounts')
            ->whereNull('received_at')->sum('company_amount');
    }
    if (Schema::hasTable('delivery_financial_accounts')) {
        $inventory['delivery_financial_accounts']['balances_by_owner_currency'] = DB::table('delivery_financial_accounts')
            ->select('owner_type', 'currency')
            ->selectRaw('COUNT(*) AS rows_count, SUM(current_balance) AS net_balance, SUM(CASE WHEN current_balance > 0 THEN current_balance ELSE 0 END) AS positive_balance, SUM(CASE WHEN current_balance < 0 THEN current_balance ELSE 0 END) AS negative_balance')
            ->groupBy('owner_type', 'currency')->get()->all();
    }
    if (Schema::hasTable('delivery_financial_transactions') && Schema::hasTable('delivery_financial_accounts')) {
        $inventory['delivery_financial_transactions']['amounts_by_type_direction_currency'] = DB::table('delivery_financial_transactions as t')
            ->join('delivery_financial_accounts as a', 'a.id', '=', 't.account_id')
            ->select('t.transaction_type', 't.direction', 'a.currency')->selectRaw('COUNT(*) AS rows_count, SUM(t.amount) AS total')
            ->groupBy('t.transaction_type', 't.direction', 'a.currency')->get()->all();
    }
    if (Schema::hasTable('cleaning_deposit_transactions')) {
        $inventory['cleaning_deposit_transactions']['recorded_amounts_by_type'] = DB::table('cleaning_deposit_transactions')
            ->select('type')->selectRaw('COUNT(*) AS rows_count, SUM(amount) AS total')->groupBy('type')->get()->all();
    }
    foreach (['orders', 'sm_orders'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'total_amount')) {
            $inventory[$table]['recorded_amounts_by_status'] = DB::table($table)
                ->select('status')->selectRaw('COUNT(*) AS rows_count, SUM(total_amount) AS total')
                ->groupBy('status')->get()->all();
        }
    }
    if (Schema::hasTable('jobs')) {
        $inventory['jobs']['by_queue'] = DB::table('jobs')->select('queue')
            ->selectRaw('COUNT(*) AS rows_count, SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) AS reserved_count, SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) AS available_count', [now()->timestamp])
            ->groupBy('queue')->orderBy('queue')->get()->all();
    }
    $configuration = [
        'environment' => $app->environment(),
        'mysql_version' => $identity->version,
        'checkout_enabled' => config('shamcash.checkout_enabled') === true,
        'commerce_required' => config('shamcash.commerce_required') === true,
        'queue_connection' => config('queue.default'),
        'queue_after_commit' => config('queue.connections.'.config('queue.default').'.after_commit'),
        'sandbox_enabled' => config('shamcash.sandbox_enabled') === true,
        'telescope_enabled' => config('telescope.enabled') === true,
        'sandbox_credentials_present' => filled(config('shamcash.sandbox.agent_key')) && filled(config('shamcash.sandbox.encryption_key')),
        'sandbox_urls_present' => filled(config('shamcash.sandbox.base_url')) && filled(config('shamcash.sandbox.callback_url')) && filled(config('shamcash.sandbox.redirect_url')),
        'live_credentials_present' => filled(config('shamcash.live.agent_key')) && filled(config('shamcash.live.encryption_key')),
        'cash_quote_enabled' => config('cleaning_v3_catalog.cash_quote_enabled') === true,
        'cash_settlement_enabled' => config('cleaning_v3_catalog.cash_settlement_enabled') === true,
        'operational_approval_enabled' => config('cleaning_v3_catalog.operational_approval_enabled') === true,
    ];

    $migrator = app('migrator');
    $available = array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')])));
    $applied = Schema::hasTable('migrations') ? DB::table('migrations')->orderBy('migration')->pluck('migration')->all() : [];
    $migrations = [
        'source_count' => count($available),
        'applied_count' => count($applied),
        'pending' => array_values(array_diff($available, $applied)),
        'applied_not_in_current_source' => array_values(array_diff($applied, $available)),
    ];
    $evidence = ['captured_at' => now()->toIso8601String(), 'configuration' => $configuration,
        'migration_inventory' => $migrations, 'inventory' => $inventory, 'routes' => $routes];
} finally {
    DB::rollBack();
}
if (in_array('--write-evidence', $argv, true)) {
    $written = file_put_contents(__DIR__.'/WP00_READONLY_EVIDENCE.json',
        json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
    if ($written === false) {
        exit(3);
    }
}
echo json_encode(['configuration' => $configuration, 'inventory' => $inventory, 'matched_routes' => count($routes)],
    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
