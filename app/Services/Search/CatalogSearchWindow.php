<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * Page-independent, bounded search candidates. The reported total is the
 * hydrated candidate window, not an unbounded count of all possible matches.
 * Explicit top_k requests retain their existing behavior.
 */
final class CatalogSearchWindow
{
    public const DEFAULT_LIMIT = 100;
}
