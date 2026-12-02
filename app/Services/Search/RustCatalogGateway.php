<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class RustCatalogGateway
{
    public const ID_FIELDS = [
        'restaurants' => 'restaurant_id',
        'meals' => 'product_id',
        'stores' => 'store_id',
        'products' => 'product_id',
    ];

    private const PAGE_SIZE = 200;

    public static function enabled(): bool
    {
        return (bool) config('rust_catalog.enabled');
    }

    public static function fingerprint(array $document): string
    {
        ksort($document);

        return hash('sha256', json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @return list<array{id:int, score:float}>|null */
    public function search(string $kind, array $payload): ?array
    {
        try {
            return $this->hits(
                $this->client()->post($this->searchPath($kind), $payload),
                $kind,
            );
        } catch (Throwable $exception) {
            Log::warning('Rust catalog search failed.', ['kind' => $kind, 'exception' => $exception::class]);

            return null;
        }
    }

    public function batchProductSearch(array $queries): ?array
    {
        try {
            $payloads = [];
            foreach ($queries as $query) {
                $key = $query['key'] ?? null;
                if (! is_string($key) || $key === '' || isset($payloads[$key])) {
                    throw new RuntimeException('Invalid or duplicate search key.');
                }
                unset($query['key']);
                $payloads[$key] = $query;
            }

            $results = [];
            foreach (array_chunk($payloads, 5, preserve_keys: true) as $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk): void {
                    foreach ($chunk as $key => $payload) {
                        $this->client($pool->as((string) $key))
                            ->post('/products/search', $payload);
                    }
                }, concurrency: count($chunk));

                foreach (array_keys($chunk) as $key) {
                    $results[$key] = $this->hits($responses[$key], 'products');
                }
            }

            return $results;
        } catch (Throwable $exception) {
            Log::warning('Rust catalog batch search failed.', ['exception' => $exception::class]);

            return null;
        }
    }

    /** @return array<string, string> Document ID to fingerprint */
    public function fingerprints(string $kind): array
    {
        $client = $this->client();
        $documents = [];
        $total = null;
        do {
            $offset = count($documents);
            $page = $client->get('/v1/'.$kind.'/documents', ['offset' => $offset, 'limit' => self::PAGE_SIZE])
                ->throw()->json();
            $rows = $page['results'] ?? null;
            $currentTotal = $page['total'] ?? null;
            $total ??= $currentTotal;
            if (! is_int($currentTotal) || $currentTotal < 0 || $currentTotal !== $total
                || ($page['offset'] ?? null) !== $offset || ($page['limit'] ?? null) !== self::PAGE_SIZE
                || ! is_array($rows) || ! array_is_list($rows)
                || count($rows) !== min(self::PAGE_SIZE, $total - $offset)) {
                throw new RuntimeException('Incomplete or inconsistent Rust catalog page.');
            }
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                if (! is_string($id) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) || isset($documents[$id])) {
                    throw new RuntimeException('Invalid or duplicate Rust catalog ID.');
                }
                $documents[$id] = self::fingerprint($row);
            }
        } while (count($documents) < $total);

        return $documents;
    }

    public function reconcile(string $kind, array $upserts = [], array $deletes = []): void
    {
        $response = $this->client(write: true)->post('/v1/'.$kind.'/reconcile', [
            'upsert' => $upserts,
            'delete_ids' => array_map(strval(...), $deletes),
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('Rust catalog batch failed with HTTP '.$response->status().'.', $response->status());
        }
        $result = $response->json();
        if (($result['upserted'] ?? null) !== count($upserts)
            || ($result['delete_requested'] ?? null) !== count($deletes)) {
            throw new RuntimeException('Rust catalog did not acknowledge the full batch.');
        }
    }

    private function searchPath(string $kind): string
    {
        if (! isset(self::ID_FIELDS[$kind])) {
            throw new RuntimeException('Unknown Rust catalog.');
        }

        return '/'.($kind === 'stores' ? 'sm-stores' : $kind).'/search';
    }

    private function hits(Response $response, string $kind): array
    {
        $rows = $response->throw()->json('results');
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Invalid Rust catalog search response.');
        }
        $hits = [];
        foreach ($rows as $row) {
            $id = filter_var($row[self::ID_FIELDS[$kind]] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $score = $row['score'] ?? null;
            if ($id === false || ! is_numeric($score) || ! is_finite((float) $score)) {
                throw new RuntimeException('Invalid Rust catalog candidate.');
            }
            $hits[$id] ??= ['id' => $id, 'score' => (float) $score];
        }

        return array_values($hits);
    }

    private function client(?PendingRequest $request = null, bool $write = false): PendingRequest
    {
        $url = mb_rtrim((string) config('rust_catalog.url'), '/');
        $token = (string) config($write ? 'rust_catalog.admin_token' : 'rust_catalog.read_token');
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        $loopback = in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
        if ($token === '' || $host === null || ($scheme !== 'https' && ! ($scheme === 'http' && $loopback))
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            throw new RuntimeException('Rust catalog URL or credential is missing or invalid.');
        }

        return ($request ?? Http::withOptions([]))->baseUrl($url)
            ->withoutRedirecting()
            ->acceptJson()
            ->asJson()
            ->withHeaders(['auth-token' => $token])
            ->connectTimeout(3)
            ->timeout(max(1, (int) config($write ? 'rust_catalog.write_timeout' : 'rust_catalog.timeout')));
    }
}
