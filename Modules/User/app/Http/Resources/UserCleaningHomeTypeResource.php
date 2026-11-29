<?php

declare(strict_types=1);

namespace Modules\User\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Support\CleaningCatalogIcons;

/**
 * @mixin CleaningHomeType
 */
final class UserCleaningHomeTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var CleaningHomeType $type */
        $type = $this->resource;
        // Some deployed databases still lack the optional display columns.
        // Reading an absent Eloquent attribute throws MissingAttributeException
        // when strict attribute access is enabled.
        $attributes = $type->getAttributes();

        return [
            'id' => $type->id,
            'section' => $type->section,
            'code' => $type->code,
            'value' => $type->booking_value,
            'title' => $type->title,
            'description' => $attributes['description'] ?? null,
            'iconKey' => ($attributes['icon_key'] ?? null) ?: $type->booking_value,
            'iconUrl' => CleaningCatalogIcons::url(($attributes['icon_key'] ?? null) ?: $type->booking_value),
            'sortOrder' => $type->sort_order,
        ];
    }

}
