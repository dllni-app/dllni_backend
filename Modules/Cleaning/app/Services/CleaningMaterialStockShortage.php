<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use InvalidArgumentException;

final class CleaningMaterialStockShortage extends InvalidArgumentException
{
    public function __construct(public readonly int $materialTypeId)
    {
        parent::__construct('V3_MATERIAL_STOCK_SHORTAGE');
    }
}
