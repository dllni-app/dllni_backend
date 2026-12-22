<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Modules\Cleaning\Models\CleaningBanner;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Services\CleaningBookingPresentation;
use Modules\Cleaning\Services\CleaningV3PublishedCatalog;
use Modules\Cleaning\Support\CleaningCatalogIcons;
use Modules\User\Http\Resources\UserCleaningBannerResource;
use Modules\User\Http\Resources\UserCleaningHomeTypeResource;

final class UserCleaningHomeContentController
{
    public function __invoke(): JsonResponse
    {
        $version = app(CleaningV3PublishedCatalog::class)->current();
        if ($version === null) {
            return response()->json([
                'success' => false,
                'code' => 'V3_CATALOG_UNAVAILABLE',
                'message' => 'The cleaning catalog has no verified publication.',
            ], 503, ['Cache-Control' => 'private, no-store']);
        }

        $items = $version->items()->where('is_enabled', true)
            ->orderBy('sort_order')->orderBy('id')->get();

        $banners = CleaningBanner::query()
            ->visibleNow()
            ->forAudience('cleaning')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $occasionBanners = CleaningBanner::query()->visibleNow()->forAudience('occasion')
            ->orderBy('sort_order')->orderBy('id')->get();

        $propertyTypes = CleaningHomeType::query()
            ->active()
            ->forSection(CleaningHomeType::SECTION_PROPERTY)
            ->whereIn('id', $items->where('source_type', 'property')->pluck('source_id'))
            ->get()->keyBy('id');
        $propertyTypes = $items->where('source_type', 'property')
            ->map(fn ($item) => $propertyTypes->get($item->source_id))->filter()->values();

        $events = CleaningEventType::query()->where('is_active', true)
            ->whereIn('id', $items->where('source_type', 'event_type')->pluck('source_id'))->with([
            'fields' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order'),
        ])->get()->keyBy('id');
        $occasionTypes = $items->where('source_type', 'event_type')
            ->map(fn ($item) => $events->get($item->source_id))->filter()
            ->map(function (CleaningEventType $event): array {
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

        $presentation = array_intersect_key(CleaningBookingPresentation::texts(), array_flip([
            'landing_title', 'landing_hint',
            'landing_property_title', 'landing_property_hint',
            'landing_occasion_title', 'landing_occasion_hint',
            'landing_hourly_title', 'landing_hourly_hint', 'landing_hourly_payment_hint',
        ]));

        // The hourly entry is a real service, not a locally invented option.
        $hourly = $items->firstWhere('source_type', 'hourly_worker');
        $hourlyService = $hourly === null ? null : [
            'key' => $hourly->item_key,
            'title' => $hourly->label_ar,
            'description' => $hourly->input_rules['descriptionAr'] ?? null,
        ];

        return response()->json([
            'catalogVersionKey' => $version->version_key,
            'catalogRevision' => $version->published_digest,
            'banners' => UserCleaningBannerResource::collection($banners),
            'occasionBanners' => UserCleaningBannerResource::collection($occasionBanners),
            'propertyTypes' => UserCleaningHomeTypeResource::collection($propertyTypes),
            'occasionTypes' => $occasionTypes,
            'presentation' => $presentation,
            'hourlyService' => $hourlyService,
        ], 200, ['Cache-Control' => 'no-cache, must-revalidate']);
    }
}
