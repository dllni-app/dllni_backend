<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class RustCatalogSync
{
    private const BATCH_SIZE = 100;

    private const MAX_BATCH_BYTES = 1_800_000;

    public function __construct(
        private readonly MeilisearchCatalogProjection $projection,
        private readonly RustCatalogGateway $gateway,
    ) {}

    public function sync(string $kind, bool $apply, bool $prune, bool $allowEmpty): array
    {
        return $this->locked($kind, function () use ($kind, $apply, $prune, $allowEmpty): array {
            $remote = $this->gateway->fingerprints($kind);
            $previous = count($remote);
            $query = $this->projection->query($kind);
            if ($apply && $prune && ! $allowEmpty && $previous > 0 && ! $query->exists()) {
                throw new RuntimeException('Refusing to prune a nonempty index from an empty source.');
            }

            $source = 0;
            $upsert = 0;
            $query->chunkById(self::BATCH_SIZE, function ($models) use ($kind, $apply, &$remote, &$source, &$upsert): void {
                $changed = [];
                foreach ($models as $model) {
                    $document = $this->document($kind, $model);
                    $id = $document['id'];
                    if (($remote[$id] ?? null) !== RustCatalogGateway::fingerprint($document)) {
                        $changed[] = $document;
                    }
                    unset($remote[$id]);
                    $source++;
                }
                if ($apply && $changed !== []) {
                    $this->upsert($kind, $changed);
                }
                $upsert += count($changed);
            });

            $deleted = 0;
            if ($apply && $prune) {
                foreach (array_chunk(array_keys($remote), self::BATCH_SIZE) as $stale) {
                    // A catalog row may have appeared after its source page was read.
                    $numericIds = array_filter($stale, is_int(...));
                    $live = $numericIds === [] ? [] : (clone $query)->whereKey($numericIds)->pluck('id')->all();
                    $remove = array_values(array_diff($stale, $live));
                    if ($remove === []) {
                        continue;
                    }
                    if (! $allowEmpty && ! (clone $query)->exists()) {
                        throw new RuntimeException('Catalog source became empty before pruning.');
                    }
                    $this->gateway->reconcile($kind, deletes: $remove);
                    $deleted += count($remove);
                }
            }

            return [
                'kind' => $kind,
                'source' => $source,
                'previous' => $previous,
                'upsert' => $upsert,
                'stale' => count($remote),
                'deleted' => $deleted,
                'applied' => $apply,
            ];
        });
    }

    public function refreshMeal(int $id): void
    {
        $this->locked('meals', function () use ($id): void {
            $meal = $this->projection->query('meals')->find($id);
            if ($meal === null) {
                $this->gateway->reconcile('meals', deletes: [$id]);
            } else {
                $this->gateway->reconcile('meals', upserts: [$this->document('meals', $meal)]);
            }
        });
    }

    private function upsert(string $kind, array $documents): void
    {
        $batch = [];
        $bytes = 0;
        foreach ($documents as $document) {
            $size = mb_strlen(json_encode($document, JSON_THROW_ON_ERROR), '8bit') + 1;
            if ($bytes + $size > self::MAX_BATCH_BYTES) {
                $this->gateway->reconcile($kind, upserts: $batch);
                $batch = [];
                $bytes = 0;
            }
            $batch[] = $document;
            $bytes += $size;
        }
        $this->gateway->reconcile($kind, upserts: $batch);
    }

    private function locked(string $kind, callable $callback): mixed
    {
        return Cache::store('file')->lock('rust-catalog-sync:'.$kind, 3600)->block(5, $callback);
    }

    private function document(string $kind, Model $model): array
    {
        $document = $this->projection->fields($kind, $model);
        $document[RustCatalogGateway::ID_FIELDS[$kind]] = $document['id'];
        if ($kind === 'meals') {
            $document['indexed_price'] = $document['discounted_price'] ?? $document['price'];
            if ($model->classification_status === 'reviewed') {
                $document['servings'] = $model->servings;
                if ($model->foodCategory?->is_active) {
                    $family = $model->foodCategory;
                    $document['category_aliases'] = array_values(array_unique(array_filter([
                        $family->name_ar, $family->name_en, $family->slug, ...($family->aliases ?? []),
                    ])));
                }
            }
        }
        if ($kind === 'stores') {
            $document['address'] = (string) $model->address;
        }
        unset($document['master_product_id']);

        foreach (['id', 'restaurant_id', 'product_id', 'store_id', 'category_id'] as $field) {
            if (isset($document[$field])) {
                $document[$field] = (string) $document[$field];
            }
        }
        foreach ($document as $field => $value) {
            if (is_string($value)) {
                $document[$field] = mb_substr($value, 0, $field === 'description' ? 4000 : 256);
            } elseif (is_array($value)) {
                $document[$field] = array_map(static fn (string $entry): string => mb_substr($entry, 0, 160), array_slice($value, 0, 64));
            }
        }

        return array_filter($document, static fn (mixed $value): bool => $value !== null);
    }
}
