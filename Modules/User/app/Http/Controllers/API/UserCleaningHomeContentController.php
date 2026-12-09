<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Modules\Cleaning\Models\CleaningBanner;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningBookingPresentation;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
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

        $presentation = array_intersect_key(CleaningBookingPresentation::texts(), array_flip([
            'landing_title', 'landing_hint',
            'landing_property_title', 'landing_property_hint',
            'landing_occasion_title', 'landing_occasion_hint',
            'landing_hourly_title', 'landing_hourly_hint', 'landing_hourly_payment_hint',
        ]));

        // The hourly entry is a real service, not a locally invented option.
        $hourlyService = null;
        if (config('cleaning_v3_catalog.read_enabled', false)) {
            $digest = CleaningV3AdminCatalogPublication::digest();
            if (is_string($digest) && preg_match('/^[a-f0-9]{64}$/D', $digest)) {
                $version = CleaningV3CatalogVersion::query()->where('status', CleaningV3CatalogVersion::PUBLISHED)
                    ->where('published_digest', $digest)->whereNotNull('published_at')->latest('published_at')->first();
                $hourly = $version?->items()->where('source_type', 'hourly_worker')->where('is_enabled', true)
                    ->orderBy('sort_order')->first();
                if ($hourly !== null) {
                    $hourlyService = ['key' => $hourly->item_key, 'title' => $hourly->label_ar,
                        'description' => $hourly->input_rules['descriptionAr'] ?? null];
                }
            }
        }

        return response()->json([
            'banners' => UserCleaningBannerResource::collection($banners),
            'propertyTypes' => UserCleaningHomeTypeResource::collection($propertyTypes),
            'occasionTypes' => $occasionTypes,
            'presentation' => $presentation,
            'hourlyService' => $hourlyService,
        ], 200, ['Cache-Control' => 'no-cache, must-revalidate']);
    }
}
