<?php

declare(strict_types=1);

return [
    // Experimental read/write adapter. Existing provider remains the default.
    // It cannot be enabled outside local/testing until production acceptance.
    'enabled' => (bool) env('MEILI_CATALOG_ENABLED', false),
    'sync_enabled' => (bool) env('MEILI_CATALOG_SYNC_ENABLED', false),
    'url' => env('MEILI_CATALOG_URL', 'http://127.0.0.1:17700'),
    'search_key' => env('MEILI_CATALOG_SEARCH_KEY', ''),
    'write_key' => env('MEILI_CATALOG_WRITE_KEY', ''),
    'timeout' => (int) env('MEILI_CATALOG_TIMEOUT', 5),
    'connect_timeout' => (int) env('MEILI_CATALOG_CONNECT_TIMEOUT', 2),
    'task_timeout' => (int) env('MEILI_CATALOG_TASK_TIMEOUT', 30),
    'embedder' => env('MEILI_CATALOG_EMBEDDER', 'e5'),
    'semantic_ratio' => (float) env('MEILI_CATALOG_SEMANTIC_RATIO', 0.3),
    // Provisional model-specific gate; not a production relevance guarantee.
    'minimum_vector_similarity' => (float) env('MEILI_CATALOG_MIN_VECTOR_SIMILARITY', 0.92),
    'indexes' => [
        'restaurants' => env('MEILI_CATALOG_RESTAURANTS_INDEX', 'poc_restaurants'),
        'meals' => env('MEILI_CATALOG_MEALS_INDEX', 'poc_restaurant_products'),
        'products' => env('MEILI_CATALOG_PRODUCTS_INDEX', 'poc_supermarket_products'),
        'stores' => env('MEILI_CATALOG_STORES_INDEX', 'poc_supermarket_stores'),
    ],
];
