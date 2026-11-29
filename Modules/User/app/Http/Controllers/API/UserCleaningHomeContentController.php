<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Modules\Cleaning\Models\CleaningBanner;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Support\CleaningCatalogIcons;
use Modules\User\Http\Resources\UserCleaningBannerResource;
use Modules\User\Http\Resources\UserCleaningHomeTypeResource;

final class UserCleaningHomeContentController
{
    public function __invoke(): JsonResponse
    {
        $banners = CleaningBanner::query()
            ->visibleNow()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $propertyTypes = CleaningHomeType::query()
            ->active()
            ->forSection(CleaningHomeType::SECTION_PROPERTY)
            ->whereIn('booking_value', ['villa', 'office', 'apartment', 'studio', 'house'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $occasionTypes = CleaningEventType::query()->where('is_active', true)->with([
            'fields' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order'),
        ])->orderBy('sort_order')->orderBy('id')->get()->map(function (CleaningEventType $event): array {
            $icon = $event->icon_key ?: $event->slug;
            return [
                'id' => $event->id,
                'section' => 'occasion',
                'code' => match ($event->slug) {'birthday' => 'birthday_party', 'funeral' => 'condolences', default => $event->slug},
                'value' => $event->slug,
                'title' => $event->name,
                'description' => $event->description,
                'iconKey' => $icon,
                'iconUrl' => CleaningCatalogIcons::url($icon, 'other'),
                'sortOrder' => $event->sort_order,
                'eventTypeId' => $event->id,
                'fields' => $event->fields->map(fn ($field): array => [
                    'id' => $field->id, 'key' => $field->key, 'label' => $field->label,
                    'type' => $field->field_type, 'required' => $field->is_required, 'options' => $field->options ?? [],
                ])->values()->all(),
            ];
        })->values();

        return response()->json([
            'banners' => UserCleaningBannerResource::collection($banners),
            'propertyTypes' => UserCleaningHomeTypeResource::collection($propertyTypes),
            'occasionTypes' => $occasionTypes,
        ]);
    }
}
