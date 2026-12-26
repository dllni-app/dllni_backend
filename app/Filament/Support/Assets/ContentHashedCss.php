<?php

declare(strict_types=1);

namespace App\Filament\Support\Assets;

use Filament\Support\Assets\Css;

final class ContentHashedCss extends Css
{
    public function getVersion(): string
    {
        return FilamentAssetVersion::forAsset($this, parent::getVersion());
    }
}
