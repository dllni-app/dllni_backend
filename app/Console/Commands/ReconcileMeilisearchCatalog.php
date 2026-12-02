<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Search\MeilisearchCatalogProjection;
use App\Services\Search\MeilisearchCatalogReconciler;
use Illuminate\Console\Command;
use Throwable;

final class ReconcileMeilisearchCatalog extends Command
{
    protected $signature = 'search:catalog-reconcile {kind? : restaurants, meals, stores or products} {--apply : Write changes to the isolated index} {--allow-empty : Explicitly allow an empty source to remove existing documents}';
    protected $description = 'Reconcile the local Meilisearch catalog against canonical MySQL data';

    public function handle(MeilisearchCatalogReconciler $reconciler): int
    {
        $kind = $this->argument('kind');
        if ($kind !== null && !in_array($kind, MeilisearchCatalogProjection::KINDS, true)) {
            $this->error('Unknown catalog kind.');
            return self::FAILURE;
        }
        $failed = false;
        foreach ($kind === null ? MeilisearchCatalogProjection::KINDS : [$kind] as $k) {
            try {
                $this->line(json_encode($reconciler->reconcile($k, (bool) $this->option('apply'), (bool) $this->option('allow-empty')), JSON_THROW_ON_ERROR));
            } catch (Throwable $e) {
                // A failed catalog must not prevent the others from recovering.
                // Return a failure status for the scheduler without leaking keys
                // or upstream response bodies.
                $this->error('Catalog reconciliation failed for '.$k.': '.$e::class);
                $failed = true;
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
