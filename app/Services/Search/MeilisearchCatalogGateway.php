<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Local migration adapter: IDs and compatibility scores only; MySQL hydration stays with existing callers. */
final class MeilisearchCatalogGateway
{
    private const FILTERS = [
        'restaurants' => ['cuisine_type'=>'string','city'=>'string','price_range'=>'string','average_rating_min'=>'gte:average_rating','is_active'=>'bool','is_featured'=>'bool'],
        'meals' => ['restaurant_id'=>'int','category_id'=>'int','item_type'=>'string','price_min'=>'gte:price','price_max'=>'lte:price','max_preparation_minutes'=>'lte:effective_preparation_time','minimum_restaurant_rating'=>'gte:restaurant_rating','is_available'=>'bool','is_featured'=>'bool'],
        'products' => ['store_id'=>'int','category_id'=>'int','price_min'=>'gte:price','price_max'=>'lte:price','is_available'=>'bool'],
        'stores' => ['is_active'=>'bool','is_featured'=>'bool','average_rating_min'=>'gte:average_rating'],
    ];

    public static function enabled(): bool
    {
        return app()->environment('local', 'testing') && (bool) config('meilisearch_catalog.enabled', false);
    }

    /** @return list<array{id:int,score:float|null}>|null */
    public function search(string $kind, array $payload, ?float $semanticRatio = null): ?array
    {
        try {
            $body = $this->body($kind, $payload, $semanticRatio);
            if ($body === null) {
                return [];
            }
            $hits = $this->client()->post('/indexes/'.$this->index($kind).'/search', $body)->throw()->json('hits');
            return $this->normalize($hits, $this->barcode($kind, $payload));
        } catch (Throwable $e) {
            // Do not log provider response bodies, query text or credentials.
            Log::warning('Meilisearch catalog search failed.', ['kind'=>$kind,'exception'=>$e::class]);
            return null;
        }
    }

    /** Preserve the existing keyed batch contract, including successful empty results. */
    public function batchSearch(array $queries): ?array
    {
        return $this->searchMany(array_map(static fn ($query) => [
            'key' => is_array($query) ? ($query['key'] ?? null) : null,
            'kind' => 'products',
            'payload' => $query,
        ], $queries));
    }

    /** Search multiple catalogs without combining their independent rankings. */
    public function searchMany(array $queries, ?float $semanticRatio = null): ?array
    {
        try {
            $result = [];
            $pending = [];
            $seen = [];
            foreach ($queries as $query) {
                $key = $query['key'] ?? null;
                if (!is_string($key) || $key === '' || isset($seen[$key])) {
                    throw new InvalidArgumentException('Invalid or duplicate batch key.');
                }
                $seen[$key] = true;
                $result[$key] = [];
                $kind = $query['kind'] ?? null;
                $payload = $query['payload'] ?? null;
                if (!is_string($kind) || !is_array($payload)) {
                    throw new InvalidArgumentException('Invalid batch catalog query.');
                }
                $body = $this->body($kind, $payload, $semanticRatio);
                if ($body !== null) {
                    $pending[] = ['key'=>$key,'barcode'=>$this->barcode($kind, $payload),'body'=>['indexUid'=>$this->index($kind)]+$body];
                }
            }
            foreach (array_chunk($pending, 50) as $chunk) {
                $rows = $this->client()->post('/multi-search', [
                    'queries'=>array_column($chunk, 'body'),
                ])->throw()->json('results');
                if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($chunk)) {
                    throw new RuntimeException('Unexpected multi-search response.');
                }
                foreach ($chunk as $i => $entry) {
                    if (($rows[$i]['indexUid'] ?? null) !== $entry['body']['indexUid']) {
                        throw new RuntimeException('Unexpected multi-search index.');
                    }
                    $result[$entry['key']] = $this->normalize($rows[$i]['hits'] ?? null, $entry['barcode']);
                }
            }
            return $result;
        } catch (Throwable $e) {
            Log::warning('Meilisearch catalog batch search failed.', ['exception'=>$e::class]);
            return null;
        }
    }

    private function barcode(string $kind, array $payload): bool
    {
        return $kind === 'products'
            && preg_match('/\A(?:[0-9]{8}|[0-9]{12,14})\z/D', trim((string) ($payload['query'] ?? ''))) === 1;
    }

    private function body(string $kind, array $payload, ?float $semanticRatio = null): ?array
    {
        $spec = self::FILTERS[$kind] ?? throw new InvalidArgumentException('Unknown catalog kind.');
        $query = trim((string) ($payload['query'] ?? ''));
        if ($query === '' || !preg_match('/[\p{L}\p{N}]/u', $query)) {
            return null;
        }
        $filters = [];
        foreach ($payload as $field => $value) {
            if ($value === null || in_array($field, ['query','top_k','key'], true)) {
                continue;
            }
            $type = $spec[$field] ?? throw new InvalidArgumentException('Unsupported search filter.');
            if ($type === 'bool') {
                if (!is_bool($value)) {
                    throw new InvalidArgumentException('Invalid boolean filter.');
                }
                $filters[] = $field.' = '.($value ? 'true' : 'false');
            } elseif ($type === 'int') {
                if (!is_scalar($value) || !preg_match('/\A[0-9]+\z/D', (string) $value) || (int) $value < 1) {
                    throw new InvalidArgumentException('Invalid identifier filter.');
                }
                $filters[] = $field.' = '.(int) $value;
            } elseif ($type === 'string') {
                if (!is_string($value)) {
                    throw new InvalidArgumentException('Invalid text filter.');
                }
                $filters[] = $field.' = '.json_encode($value, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            } else {
                [$op,$target] = explode(':', $type, 2);
                if (!is_numeric($value) || !is_finite((float) $value)) {
                    throw new InvalidArgumentException('Invalid numeric filter.');
                }
                $filters[] = $target.($op === 'gte' ? ' >= ' : ' <= ').json_encode((float) $value, JSON_THROW_ON_ERROR);
            }
        }
        $semanticRatio ??= (float) config('meilisearch_catalog.semantic_ratio', 0.3);
        $barcode = $this->barcode($kind, $payload);
        $body = [
            'q'=>$barcode ? '' : $query,
            'limit'=>max(1,min(1000,(int) ($payload['top_k'] ?? 5))),
            'attributesToRetrieve'=>['id'],
            'showRankingScore'=>true,
            'showRankingScoreDetails'=>true,
        ];
        if ($barcode) {
            $filters[] = 'barcode = '.json_encode($query, JSON_THROW_ON_ERROR);
        } elseif (mb_strlen($query) > 2 && $semanticRatio > 0) {
            $body['hybrid'] = [
                'embedder'=>(string) config('meilisearch_catalog.embedder', 'e5'),
                'semanticRatio'=>max(0.0,min(1.0,$semanticRatio)),
            ];
        }
        if ($filters !== []) {
            $body['filter'] = $filters;
        }
        return $body;
    }

    /** Scores are deliberately conservative compatibility values, not raw hybrid ranks. */
    private function normalize(mixed $hits, bool $barcode): array
    {
        if (!is_array($hits) || !array_is_list($hits)) {
            throw new RuntimeException('Unexpected hits response.');
        }
        $result = [];
        $seen = [];
        foreach ($hits as $hit) {
            if (!is_array($hit) || !isset($hit['id']) || !ctype_digit((string) $hit['id']) || (int) $hit['id'] < 1) {
                throw new RuntimeException('Unexpected catalog ID.');
            }
            $id = (int) $hit['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $details = $hit['_rankingScoreDetails'] ?? [];
            $score = null;
            if ($barcode) {
                $score = 1.0;
            } elseif (isset($details['vectorSort'])) {
                $similarity = $details['vectorSort']['similarity'] ?? null;
                if (!is_numeric($similarity) || (float) $similarity < (float) config('meilisearch_catalog.minimum_vector_similarity', 0.92)) {
                    continue;
                }
                // Meili's normalized cosine is (1 + cosine)/2 for this unshifted embedder.
                $score = max(0.0,min(1.0,2.0*(float) $similarity-1.0));
            } elseif (isset($details['words']) && is_numeric($hit['_rankingScore'] ?? null)) {
                // Do not let a lexical ranking value masquerade as a strong semantic match.
                $score = max(0.0,min(0.89,(float) $hit['_rankingScore']));
            } else {
                // No recognized score details: fail closed rather than treating as a strong match.
                continue;
            }
            $seen[$id] = true;
            $result[] = ['id'=>$id,'score'=>$score];
        }
        return $result;
    }

    /** @return array<int,array<string,mixed>> */
    public function documents(string $kind): array
    {
        $index = $this->writeIndex($kind);
        $client = $this->client(true);
        $documents = [];
        $offset = 0;
        $expectedTotal = null;
        do {
            $page = $client->get('/indexes/'.$index.'/documents', ['limit'=>200,'offset'=>$offset])->throw()->json();
            $rows = $page['results'] ?? null;
            $total = $page['total'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || !is_int($total) || $total < 0) {
                throw new RuntimeException('Invalid catalog document page.');
            }
            $expectedTotal ??= $total;
            if ($total !== $expectedTotal || $offset + count($rows) > $total) {
                throw new RuntimeException('Catalog changed while reading index pages.');
            }
            foreach ($rows as $doc) {
                if (!is_array($doc) || !isset($doc['id']) || !ctype_digit((string) $doc['id']) || (int) $doc['id'] < 1 || isset($documents[(int) $doc['id']])) {
                    throw new RuntimeException('Invalid or duplicate catalog document.');
                }
                $documents[(int) $doc['id']] = $doc;
            }
            $offset += count($rows);
            if ($offset < $total && $rows === []) {
                throw new RuntimeException('Incomplete catalog document page.');
            }
        } while ($offset < $total);
        if (count($documents) !== $total) {
            throw new RuntimeException('Inconsistent index document count.');
        }
        return $documents;
    }

    public function replaceDocuments(string $kind, array $documents): void
    {
        if ($documents === []) return;
        $client = $this->client(true);
        $index = $this->writeIndex($kind);
        foreach (array_chunk(array_values($documents), 100) as $chunk) {
            $this->awaitTask($client, $client->post('/indexes/'.$index.'/documents', $chunk)->throw()->json('taskUid'));
        }
    }

    public function deleteDocuments(string $kind, array $ids): void
    {
        if ($ids === []) return;
        $client = $this->client(true);
        $index = $this->writeIndex($kind);
        foreach (array_chunk(array_values($ids), 100) as $chunk) {
            $this->awaitTask($client, $client->post('/indexes/'.$index.'/documents/delete-batch', $chunk)->throw()->json('taskUid'));
        }
    }

    public function replaceMeal(int $id, ?array $document): void
    {
        if ($document === null) {
            $this->deleteDocuments('meals', [$id]);
        } else {
            $this->replaceDocuments('meals', [['id'=>$id]+$document]);
        }
    }

    private function awaitTask(PendingRequest $client, mixed $task): void
    {
        if (!is_int($task)) {
            throw new RuntimeException('Missing Meilisearch task ID.');
        }
        $deadline = microtime(true) + max(1,(int) config('meilisearch_catalog.task_timeout', 30));
        do {
            $state = $client->get('/tasks/'.$task)->throw()->json('status');
            if ($state === 'succeeded') return;
            if (in_array($state, ['failed','canceled'], true)) {
                throw new RuntimeException('Meilisearch index task did not succeed.');
            }
            if (!in_array($state,['enqueued','processing'],true)) {
                throw new RuntimeException('Unexpected Meilisearch task state.');
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Meilisearch index task timed out.');
    }

    private function writeIndex(string $kind): string
    {
        $index = $this->index($kind);
        if (!str_starts_with($index, 'poc_')) {
            throw new RuntimeException('Write operations require an isolated poc_ index.');
        }
        return $index;
    }

    private function index(string $kind): string
    {
        $index = (string) config('meilisearch_catalog.indexes.'.$kind);
        if (!preg_match('/\A[a-zA-Z0-9_-]+\z/D', $index)) {
            throw new RuntimeException('Invalid catalog index configuration.');
        }
        return $index;
    }

    private function client(bool $write = false): PendingRequest
    {
        if (!self::enabled()) {
            throw new RuntimeException('Local search experiment is disabled.');
        }
        $url = rtrim((string) config('meilisearch_catalog.url'), '/');
        $key = (string) config('meilisearch_catalog.'.($write ? 'write_key' : 'search_key'));
        if ($key === '' || !in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1','localhost','::1'], true)) {
            throw new RuntimeException('Incomplete or non-local catalog configuration.');
        }
        return Http::baseUrl($url)->acceptJson()->asJson()->withToken($key)
            ->connectTimeout(max(1,(int) config('meilisearch_catalog.connect_timeout',2)))
            ->timeout(max(1,(int) config('meilisearch_catalog.timeout',5)));
    }
}
