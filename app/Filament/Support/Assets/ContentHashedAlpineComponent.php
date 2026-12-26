<?php

declare(strict_types=1);

namespace App\Filament\Support\Assets;

use Filament\Support\Assets\AlpineComponent;

final class ContentHashedAlpineComponent extends AlpineComponent
{
    public function getVersion(): string
    {
        return FilamentAssetVersion::forAsset($this, parent::getVersion());
    }
}
