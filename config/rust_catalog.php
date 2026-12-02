<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('DALLELNI_RUST_SEARCH_ENABLED', false),
    'url' => env('DALLELNI_RUST_SEARCH_URL', 'http://127.0.0.1:9530'),
    'read_token' => env('DALLELNI_RUST_SEARCH_READ_TOKEN', ''),
    'admin_token' => env('DALLELNI_RUST_SEARCH_ADMIN_TOKEN', ''),
    'timeout' => (int) env('DALLELNI_RUST_SEARCH_TIMEOUT', 10),
    'write_timeout' => (int) env('DALLELNI_RUST_SEARCH_WRITE_TIMEOUT', 180),
];
