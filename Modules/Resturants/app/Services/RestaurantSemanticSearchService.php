<?php

declare(strict_types=1);

namespace Modules\Resturants\Services;

use App\Services\Search\RustCatalogGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RestaurantSemanticSearchService
{
    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{id:int, score:float|null}>|null
     */
    public function search(array $payload): ?array
    {
        if (RustCatalogGateway::enabled()) {
            return app(RustCatalogGateway::class)->search('restaurants', $payload);
        }

        if (\App\Services\Search\MeilisearchCatalogGateway::enabled()) {
            return app(\App\Services\Search\MeilisearchCatalogGateway::class)->search('restaurants', $payload);
        }

        $baseUrl = (string) config('services.dallelni_search.restaurants_base_url');
        $authToken = (string) config('services.dallelni_search.auth_token');
        $timeout = (int) config('services.dallelni_search.timeout', 10);

        if ($baseUrl === '' || $authToken === '') {
            Log::warning('Semantic restaurant search configuration is incomplete.');

            return null;
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders(['auth-token' => $authToken])
                ->post(mb_rtrim($baseUrl, '/').'/search', $payload)
                ->throw();

            $results = $response->json('results');
            if (! is_array($results)) {
                return [];
            }

            $normalized = [];
            foreach ($results as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $id = $item['restaurant_id'] ?? $item['id'] ?? null;
                if (! is_numeric($id)) {
                    continue;
                }

                $score = $item['score'] ?? null;
                $normalized[] = [
                    'id' => (int) $id,
                    'score' => is_numeric($score) ? (float) $score : null,
                ];
            }

            return $normalized;
        } catch (Throwable $exception) {
            Log::warning('Semantic restaurant search request failed.', [
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
