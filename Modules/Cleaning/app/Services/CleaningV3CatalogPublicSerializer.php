<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Models\CleaningDirtinessLevel;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningSpecialService;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningEventType;

/**
 * Sanitizes a published catalog snapshot for a public, non-financial read.
 * Never returns V2 tariffs, booking data, internal input_rules or drafts.
 */
final class CleaningV3CatalogPublicSerializer
{
    public const SUPPORTED_COMPONENT_IDS = [
        'text', 'numeric', 'stepper', 'select', 'multiselect', 'room_builder',
        'property_builder', 'location', 'date_time', 'recurrence_preview', 'addons', 'summary',
    ];

    public function serialize(CleaningV3CatalogVersion $version, string $locale): array
    {
        $version->loadMissing('items.presets', 'items.tariffRules');
        $enabled = $version->items
            ->where('is_enabled', true)
            ->where('source_type', '!=', 'equipment')
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
        // Presentation belongs to the existing master definitions, not the
        // immutable financial snapshot. Load each definition type once.
        $sources = [];
        foreach ([
            'property' => CleaningHomeType::class,
            'room' => CleaningRoomType::class,
            'special_service' => CleaningSpecialService::class,
            'material' => CleaningMaterialType::class,
            'event_type' => CleaningEventType::class,
        ] as $type => $model) {
            $ids = $enabled->where('source_type', $type)->pluck('source_id')->unique();
            $sources[$type] = $ids->isEmpty() ? collect() : $model::query()->whereIn('id', $ids)
                ->when($type === 'special_service', fn ($query) => $query->with('category'))
                ->get()->keyBy('id');
        }
        $dirtLabels = CleaningDirtinessLevel::query()->where('is_active', true)
            ->pluck('name', 'slug')->all();
        $items = $enabled
            ->map(fn ($item): array => $this->item($item, $locale, ($sources[$item->source_type] ?? collect())->get($item->source_id), $dirtLabels))
            ->values()
            ->all();

        // The live allowance is informational until the server issues a quote.
        // Read the same setting used by commercial pricing, never a client default.
        $financialSettings = \App\Models\CleaningFinancialSetting::query()->orderBy('id')->limit(2)->get();
        $setting = $financialSettings->count() === 1 ? $financialSettings->first() : null;
        $travelRate = $setting !== null && $setting->travel_markup_type === 'worker_allowance'
            && is_numeric($setting->travel_markup_value) && (float) $setting->travel_markup_value >= 0
            ? (string) $setting->travel_markup_value : null;

        return [
            'travelAllowancePerWorkerSyp' => $travelRate,
            'schemaVersion' => 3,
            'rendererRevision' => 1,
            'catalogVersionKey' => (string) $version->version_key,
            'catalogRevision' => (string) $version->published_digest,
            'locale' => $locale,
            'presentation' => CleaningBookingPresentation::texts(),
            'capabilities' => [
                'readOnlyPreview' => true,
                'quoteEnabled' => false,
                'cashQuoteEnabled' => $version->status === CleaningV3CatalogVersion::PUBLISHED
                    && (config('shamcash.cleaning_required') !== true
                        || (config('cleaning_v3_catalog.dual_payment_enabled', false) === true
                            && config('cleaning_v3_catalog.cash_settlement_enabled', false)))
                    && config('cleaning_v3_catalog.admin_publication_enabled', false)
                    && config('cleaning_v3_catalog.read_enabled', false)
                    && config('cleaning_v3_catalog.cash_quote_enabled', false)
                    && config('cleaning_v3_catalog.new_quote_archive_enabled', false),
                'shamCashQuoteEnabled' => $version->status === CleaningV3CatalogVersion::PUBLISHED
                    && (config('shamcash.cleaning_required') === true
                        || config('cleaning_v3_catalog.dual_payment_enabled', false) === true)
                    && config('shamcash.checkout_enabled') === true
                    && config('cleaning_v3_catalog.admin_publication_enabled', false)
                    && config('cleaning_v3_catalog.read_enabled', false)
                    && config('cleaning_v3_catalog.new_quote_archive_enabled', false),
                'createEnabled' => false,
                'serverSupportedComponents' => self::SUPPORTED_COMPONENT_IDS,
                'minimumRendererRevision' => 1,
            ],
            'items' => $items,
        ];
    }

    private function item(mixed $item, string $locale, mixed $source = null, array $dirtLabels = []): array
    {
        $rules = is_array($item->input_rules) ? $item->input_rules : [];
        $defaultComponent = match ((string) $item->measurement_mode) {
            'count', 'piece' => 'stepper',
            'sqm', 'linear_meter', 'hour' => 'numeric',
            default => 'text',
        };
        $component = (string) ($rules['componentId'] ?? $defaultComponent);
        // Unknown/conditional rules must NOT silently disappear from a public
        // schema and turn a mandatory control into an unvalidated answer.
        $knownRuleKeys = ['componentId', 'descriptionAr', 'descriptionEn', 'min', 'max', 'step', 'maxSelections', 'scopeLabels', 'propertyKeys', 'equipmentAssetIds', 'equipmentUnitPriceSyp', 'equipmentServiceKeys', 'splitUnitQuantity', 'materialSupply', 'materialRoomSize', 'materialRoomCode', 'materialServiceQuantities', 'roomAreaBounds', 'roomAreaRates', 'propertyAreaPricing'];
        $costOnlyMaterial = app(CleaningV3MaterialSupply::class)->isCostOnly($item);
        if ($costOnlyMaterial) {
            $component = 'addons';
        }
        $scopeCatalog = app(CleaningV3DeepScopeCatalog::class);
        $unsupportedRules = array_diff(array_keys($rules), $knownRuleKeys) !== []
            || ! $scopeCatalog->validLabels($rules['scopeLabels'] ?? [])
            || ! app(CleaningV3TaskSplitPolicy::class)->valid($item);
        $label = $locale === 'en' && filled($item->label_en)
            ? (string) $item->label_en : (string) $item->label_ar;
        if ($locale === 'ar' && ($source instanceof CleaningSpecialService || $source instanceof CleaningEventType)) {
            $label = (string) $source->name;
        }
        $description = $rules[$locale === 'en' ? 'descriptionEn' : 'descriptionAr']
            ?? $rules['descriptionAr'] ?? null;
        if ($source !== null && ! $source instanceof CleaningRoomType
            && ! $source instanceof CleaningMaterialType
            && ($locale !== 'en' || blank($rules['descriptionEn'] ?? null))
            && filled($source->description)) {
            $description = (string) $source->description;
        }

        $constraints = [];
        foreach (['min', 'max', 'step'] as $name) {
            if (isset($rules[$name]) && is_numeric($rules[$name])
                && is_finite((float) $rules[$name])) {
                $constraints[$name] = (float) $rules[$name];
            }
        }
        if (isset($rules['maxSelections']) && is_int($rules['maxSelections'])) {
            $constraints['maxSelections'] = max(0, $rules['maxSelections']);
        }

        if (array_intersect(array_keys($rules), ['equipmentAssetIds', 'equipmentUnitPriceSyp', 'equipmentServiceKeys']) !== []) {
            $unsupportedRules = true;
        }

        $options = $item->presets->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->map(static fn ($preset): array => [
                'key' => (string) $preset->preset_key,
                'label' => $locale === 'en' && filled($preset->label_en)
                    ? (string) $preset->label_en : (string) $preset->label_ar,
                'minimumValue' => (float) $preset->minimum_value,
                'maximumValue' => (float) $preset->maximum_value,
            ])->values()->all();

        return [
            'key' => (string) $item->item_key,
            'componentId' => $component,
            'label' => $label,
            'description' => is_string($description) ? $description : null,
            ...($source instanceof CleaningRoomType ? [
                'roomName' => (string) $source->name,
                'roomSizeKey' => $rules['materialRoomSize'] ?? null,
                'regularDescription' => $source->regular_description,
                'deepDescription' => $source->deep_description,
            ] : []),
            ...($item->source_type === 'room' && isset($rules['roomAreaBounds']) ? [
                'roomAreaBoundsSqm' => $rules['roomAreaBounds'],
                'roomAreaComponentKey' => 'room-'.$item->source_id,
            ] : []),
            ...($item->source_type === 'property' && isset($rules['propertyAreaPricing']) ? [
                'roomDirtLevelKeys' => array_keys($rules['propertyAreaPricing']['dirt'] ?? []),
                'roomDirtLevelLabels' => array_intersect_key($dirtLabels, $rules['propertyAreaPricing']['dirt'] ?? []),
            ] : []),
            ...($source instanceof CleaningSpecialService && $source->category?->is_active ? [
                'categoryKey' => (string) $source->category->slug,
                'categoryLabel' => (string) $source->category->name,
            ] : []),
            'sourceType' => (string) $item->source_type,
            ...($costOnlyMaterial ? ['costOnlyMaterial' => true] : []),
            'sourceId' => (int) $item->source_id,
            'propertyScopeConfigured' => array_key_exists('propertyKeys', $rules),
            'propertyKeys' => app(CleaningV3PropertyFormSelector::class)->validKeys($rules['propertyKeys'] ?? null)
                ? $rules['propertyKeys'] : [],
            'required' => (bool) $item->required,
            'measurementMode' => (string) $item->measurement_mode,
            'constraints' => $constraints,
            'choices' => $options,
            'wholePreviewModes' => ! $unsupportedRules && in_array($component, ['numeric', 'stepper'], true)
                ? $item->tariffRules->where('is_enabled', true)->where('scope_key', 'whole')
                    ->pluck('cleaning_mode')->filter(fn ($mode) => in_array($mode, ['regular', 'deep'], true))
                    ->unique()->sort()->values()->all()
                : [],
            'deepScopeChoices' => ! $unsupportedRules && in_array($component, ['numeric', 'stepper'], true)
                ? $scopeCatalog->choices($item) : [],
            'mediaUrl' => match (true) {
                $source instanceof CleaningRoomType => \Modules\Cleaning\Support\CleaningCatalogIcons::url($source->icon_key),
                $source instanceof CleaningHomeType => \Modules\Cleaning\Support\CleaningCatalogIcons::url($source->icon_key),
                $source instanceof CleaningEventType => \Modules\Cleaning\Support\CleaningCatalogIcons::url($source->icon_key, 'other'),
                $source instanceof CleaningMaterialType => \Modules\Cleaning\Support\CleaningCatalogIcons::url($source->icon_key, 'hero_sparkles'),
                $source instanceof CleaningSpecialService => $source->imageUrl()
                    ?? \Modules\Cleaning\Support\CleaningCatalogIcons::url($source->icon_key, 'hero_sparkles'),
                default => null,
            },
            'supportedByServer' => in_array($component, self::SUPPORTED_COMPONENT_IDS, true) && ! $unsupportedRules,
            'unsupportedRules' => $unsupportedRules,
        ];
    }
}
