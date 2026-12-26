<?php

declare(strict_types=1);

namespace App\Filament\Support\Assets;

use Filament\Support\Assets\Js;

final class ContentHashedJs extends Js
{
    public function getVersion(): string
    {
        return FilamentAssetVersion::forAsset($this, parent::getVersion());
    }
}
