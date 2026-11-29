<?php

declare(strict_types=1);

namespace Modules\Cleaning\Support;

final class CleaningCatalogIcons
{
    private const ICONS = [
        'home' => 'home_outlined',
        'villa' => 'villa_outlined',
        'office' => 'business_outlined',
        'apartment' => 'apartment_outlined',
        'studio' => 'weekend_outlined',
        'family_dinner' => 'dinner_dining_outlined',
        'birthday' => 'cake_outlined',
        'large_gathering' => 'groups_2_outlined',
        'funeral' => 'volunteer_activism_outlined',
        'other' => 'celebration_outlined',
        'bedroom' => 'bedroom_parent_outlined',
        'bathroom' => 'bathtub_outlined',
        'kitchen' => 'soup_kitchen_outlined',
        'living_room' => 'chair_alt_outlined',
        'balcony' => 'balcony_outlined',
        'corridor' => 'meeting_room_outlined',
        'shed' => 'garage_outlined',
        'study' => 'desktop_windows_outlined',
        'garden' => 'park_outlined',
        'dining_room' => 'dining_outlined',
        'laundry' => 'local_laundry_service_outlined',
        'stairs' => 'stairs_outlined',
    ];

    private const ALIASES = [
        'house' => 'home', 'room' => 'home', 'birthday_party' => 'birthday', 'condolences' => 'funeral',
        'bed' => 'bedroom', 'bedroom_parent_outlined' => 'bedroom', 'bath' => 'bathroom', 'bathtub' => 'bathroom',
        'toilet' => 'bathroom', 'soup_kitchen' => 'kitchen', 'sofa' => 'living_room', 'chair' => 'living_room',
        'door' => 'corridor', 'meeting_room' => 'corridor', 'garage' => 'shed', 'storage' => 'shed',
        'warehouse' => 'shed', 'desk' => 'study', 'yard' => 'garden', 'dining' => 'dining_room',
        'washing_machine' => 'laundry', 'staircase' => 'stairs',
    ];

    public static function key(?string $value, string $fallback = 'home'): string
    {
        $key = str_replace('-', '_', mb_strtolower(trim((string) $value)));
        $key = self::ALIASES[$key] ?? $key;

        return array_key_exists($key, self::ICONS) ? $key : (array_key_exists($fallback, self::ICONS) ? $fallback : 'home');
    }

    public static function path(?string $value, string $fallback = 'home'): string
    {
        return 'images/cleaning-catalog-icons/'.self::ICONS[self::key($value, $fallback)].'.svg';
    }

    public static function url(?string $value, string $fallback = 'home'): string
    {
        return asset(self::path($value, $fallback));
    }

    public static function options(): array
    {
        return collect(array_keys(self::ICONS))->mapWithKeys(fn (string $key): array => [
            $key => __('cleaning_catalog.icons.'.$key),
        ])->all();
    }

    public static function htmlOptions(?string $current = null): array
    {
        $options = self::options();
        if (filled($current) && ! array_key_exists($current, $options)) {
            $options[$current] = __('cleaning_catalog.icons.'.self::key($current));
        }

        return collect($options)->mapWithKeys(fn (string $label, string $key): array => [
            $key => '<span style="display:inline-flex;align-items:center;gap:8px"><span aria-hidden="true" style="display:inline-block;width:24px;height:24px;background:currentColor;mask:url(\''.e(self::url($key)).'\') center/contain no-repeat"></span>'.e($label).'</span>',
        ])->all();
    }
}
