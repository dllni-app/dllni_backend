<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Search\RustCatalogGateway;
use App\Services\Search\RustCatalogSync;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SyncRustCatalog extends Command
{
    protected $signature = 'search:rust-sync
        {kind? : restaurants, meals, stores or products. Omit to sync all four}
        {--apply : Send changed documents to Rust. Without this option, preview changes}
        {--prune : With --apply, delete documents absent from the Laravel catalog}
        {--allow-empty : With --apply and --prune, allow clearing an index from an empty source}';

    protected $description = 'Synchronize Laravel catalog data with the standalone Rust search API';

    public function handle(RustCatalogSync $sync): int
    {
        $kind = $this->argument('kind');
        if ($kind !== null && ! isset(RustCatalogGateway::ID_FIELDS[$kind])) {
            $this->error('Expected restaurants, meals, stores or products.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $prune = (bool) $this->option('prune');
        $allowEmpty = (bool) $this->option('allow-empty');
        if ($allowEmpty && (! $apply || ! $prune)) {
            $this->error('--allow-empty requires --apply and --prune.');

            return self::FAILURE;
        }
        if (! config('rust_catalog.read_token') || ($apply && ! config('rust_catalog.admin_token'))) {
            $this->error('Configure the Rust read token, and the separate admin token for --apply.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($kind === null ? array_keys(RustCatalogGateway::ID_FIELDS) : [$kind] as $catalog) {
            try {
                $this->line(json_encode($sync->sync($catalog, $apply, $prune, $allowEmpty), JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                $status = $exception instanceof RequestException ? $exception->response->status() : null;
                Log::warning('Rust catalog sync failed.', [
                    'kind' => $catalog,
                    'exception' => $exception::class,
                    'status' => $status,
                ]);
                $this->error("Rust sync failed for {$catalog} (".($status === null ? class_basename($exception) : "HTTP {$status}").').');
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
