<?php

declare(strict_types=1);

namespace App\Filament\Support\Assets;

use Filament\Support\Assets\Asset;

final class FilamentAssetVersion
{
    /**
     * @var array<string, ?string>
     */
    private static array $hashes = [];

    public static function forAsset(Asset $asset, string $baseVersion): string
    {
        if ($asset->isRemote()) {
            return $baseVersion;
        }

        $publicPath = $asset->getPublicPath();

        if (! array_key_exists($publicPath, self::$hashes)) {
            $hash = is_file($publicPath) ? @md5_file($publicPath) : false;
            self::$hashes[$publicPath] = is_string($hash) && $hash !== ''
                ? substr($hash, 0, 8)
                : null;
        }

        $shortHash = self::$hashes[$publicPath];

        return $shortHash !== null
            ? "{$baseVersion}-{$shortHash}"
            : $baseVersion;
    }

    public static function flush(): void
    {
        self::$hashes = [];
    }
}
