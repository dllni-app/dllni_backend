<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Local-only reconciliation. Never writes business data or clears an index. */
final class MeilisearchCatalogReconciler
{
    public function __construct(
        private readonly MeilisearchCatalogGateway $gateway,
        private readonly MeilisearchCatalogProjection $projection,
    ) {}

    private function assertLocal(): void
    {
        if (!MeilisearchCatalogGateway::enabled()) throw new RuntimeException('Local catalog adapter is disabled.');
        $connection = config('database.default');
        $host = config('database.connections.'.$connection.'.host');
        $memory = $connection === 'sqlite' && config('database.connections.sqlite.database') === ':memory:' && app()->environment('testing');
        if (!$memory && !in_array($host, ['127.0.0.1','localhost','::1'], true)) {
            throw new RuntimeException('Catalog reconciliation requires a verified local database.');
        }
    }

    private function locked(string $kind, callable $callback): mixed
    {
        $this->assertLocal();
        $index = (string) config('meilisearch_catalog.indexes.'.$kind);
        if (!preg_match('/\Apoc_[A-Za-z0-9_-]+\z/D', $index)) {
            throw new RuntimeException('Catalog reconciliation requires an isolated poc_ index.');
        }
        return Cache::store('file')->lock('meili-catalog:'.$index, 900)->block(5, $callback);
    }

    public function refreshMeal(int $id): void
    {
        $this->locked('meals', function () use ($id): void {
            $meal = $this->projection->query('meals')->find($id);
            $this->gateway->replaceMeal($id, $meal ? $this->projection->fields('meals', $meal) : null);
        });
    }

    /** Build a complete canonical snapshot before any deletion. */
    public function reconcile(string $kind, bool $apply = false, bool $allowEmpty = false): array
    {
        return $this->locked($kind, function () use ($kind, $apply, $allowEmpty): array {
            $existing = $this->gateway->documents($kind);
            $wanted = [];
            $query = $this->projection->query($kind);
            $query->chunkById(100, function ($models) use ($kind, &$wanted): void {
                foreach ($models as $model) {
                    $doc = $this->projection->fields($kind, $model);
                    $wanted[$doc['id']] = $doc;
                }
            });
            if ($wanted === [] && $existing !== [] && !$allowEmpty) {
                throw new RuntimeException('Refusing to remove an entire nonempty index without explicit --allow-empty.');
            }
            $changed = [];
            foreach ($wanted as $id => $doc) {
                if (!isset($existing[$id]) || !$this->same($existing[$id], $doc)) {
                    $changed[$id] = $doc;
                }
            }
            $stale = array_keys(array_diff_key($existing, $wanted));
            $stats = ['kind'=>$kind,'source'=>count($wanted),'previous'=>count($existing),'upsert'=>count($changed),'delete'=>count($stale),'applied'=>$apply];
            if (!$apply) return $stats;

            // Re-read changed records before submission. Bulk SQL writers do
            // not share the index lock, so the original snapshot may be stale.
            // Changes after this read remain eventual-consistency work for
            // the next pass; the index is never an authority for business data.
            $upserted = 0;
            foreach (array_chunk(array_keys($changed), 100) as $ids) {
                $fresh = [];
                foreach ($this->projection->query($kind)->whereKey($ids)->get() as $model) {
                    $doc = $this->projection->fields($kind, $model);
                    if (!isset($existing[$doc['id']]) || !$this->same($existing[$doc['id']], $doc)) {
                        $fresh[$doc['id']] = $doc;
                    }
                }
                $upserted += count($fresh);
                $this->gateway->replaceDocuments($kind, $fresh);
                // Rows disappearing during the pass are reconsidered below.
                $live = $this->projection->query($kind)->whereKey($ids)->pluck('id')->all();
                $stale = array_merge($stale, array_intersect(array_merge(array_keys($existing), array_keys($fresh)), array_diff($ids, $live)));
            }
            $deleted = 0;
            foreach (array_chunk(array_values(array_unique($stale)), 100) as $ids) {
                $live = $this->projection->query($kind)->whereKey($ids)->pluck('id')->all();
                $remove = array_values(array_diff($ids, $live));
                if ($remove !== [] && !$allowEmpty && !$this->projection->query($kind)->exists()) {
                    throw new RuntimeException('Source became empty during reconciliation; refusing deletion.');
                }
                $this->gateway->deleteDocuments($kind, $remove);
                $deleted += count($remove);
            }
            $stats['upsert'] = $upserted;
            $stats['delete'] = $deleted;
            return $stats;
        });
    }

    private function same(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);
        // JSON normalizes integral floats returned as integers by the search engine.
        return json_encode($a, JSON_THROW_ON_ERROR) === json_encode($b, JSON_THROW_ON_ERROR);
    }
}
