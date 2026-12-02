<?php

declare(strict_types=1);

return [
    // Local-only V2 descriptive ranking experiment. Existing Gemini path stays the default.
    'enabled' => (bool) env('LOCAL_RESTAURANT_INTENT_ENABLED', false),
    'url' => env('LOCAL_RESTAURANT_INTENT_URL', 'http://127.0.0.1:11435'),
    'model' => env('LOCAL_RESTAURANT_INTENT_MODEL', 'qwen3:4b-q4_K_M'),
    'timeout' => (int) env('LOCAL_RESTAURANT_INTENT_TIMEOUT', 20),
];
