<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Modules\Cleaning\Models\CleaningV3CatalogVersion;

/** Resolve the same verified publication for every customer catalog surface. */
final class CleaningV3PublishedCatalog
{
    public function current(): ?CleaningV3CatalogVersion
    {
        if (! config('cleaning_v3_catalog.read_enabled', false)) {
            return null;
        }

        $digest = CleaningV3AdminCatalogPublication::digest();
        if (! is_string($digest) || ! preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            return null;
        }

        return CleaningV3CatalogVersion::query()
            ->where('status', CleaningV3CatalogVersion::PUBLISHED)
            ->where('published_digest', $digest)
            ->whereNotNull('published_at')
            ->latest('published_at')
            ->first();
    }
}
