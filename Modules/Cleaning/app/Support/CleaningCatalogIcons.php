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

    /** Installed and versioned SVGs are the allowlist. Never resolve arbitrary paths or URLs. */
    private static function library(): array
    {
        static $icons;
        if ($icons !== null) {
            return $icons;
        }

        $icons = [];
        foreach (glob(public_path('images/cleaning-catalog-icons/heroicons/o-*.svg')) ?: [] as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            if (preg_match('/^o-([a-z0-9-]+)$/D', $name, $matches)) {
                $key = 'hero_'.str_replace('-', '_', $matches[1]);
                $icons[$key] = 'heroicons/'.$name;
            }
        }
        ksort($icons);

        return $icons;
    }

    private static function all(): array
    {
        return self::ICONS + self::library();
    }

    public static function key(?string $value, string $fallback = 'home'): string
    {
        $key = str_replace('-', '_', mb_strtolower(trim((string) $value)));
        $key = self::ALIASES[$key] ?? $key;
        $icons = self::all();

        return array_key_exists($key, $icons) ? $key : (array_key_exists($fallback, $icons) ? $fallback : 'home');
    }

    public static function path(?string $value, string $fallback = 'home'): string
    {
        return 'images/cleaning-catalog-icons/'.self::all()[self::key($value, $fallback)].'.svg';
    }

    public static function url(?string $value, string $fallback = 'home'): string
    {
        return asset(self::path($value, $fallback));
    }

    public static function label(?string $value): string
    {
        $key = self::key($value);
        if (! str_starts_with($key, 'hero_')) {
            return __('cleaning_catalog.icons.'.$key);
        }

        $name = substr($key, 5);
        $arabic = [
            'home' => 'منزل', 'home_modern' => 'منزل حديث', 'building_office' => 'مكتب',
            'building_office_2' => 'مبنى إداري', 'building_storefront' => 'متجر',
            'building_library' => 'مكتبة', 'building_utensils' => 'مطبخ',
            'academic_cap' => 'دراسة', 'book_open' => 'قراءة', 'books' => 'كتب',
            'computer_desktop' => 'حاسوب مكتبي', 'tv' => 'تلفاز', 'device_tablet' => 'جهاز لوحي',
            'musical_note' => 'موسيقى', 'play_circle' => 'ترفيه', 'film' => 'سينما',
            'camera' => 'تصوير', 'photo' => 'صور', 'puzzle_piece' => 'ألعاب',
            'cube' => 'مخزن', 'archive_box' => 'تخزين', 'archive_box_arrow_down' => 'أرشيف',
            'inbox_stack' => 'رفوف', 'truck' => 'مرآب', 'key' => 'مدخل',
            'window' => 'نافذة', 'squares_2x2' => 'غرف متعددة', 'rectangle_group' => 'مساحات',
            'sun' => 'مساحة خارجية', 'cloud' => 'هواء', 'beaker' => 'مختبر',
            'fire' => 'مدفأة', 'light_bulb' => 'إضاءة', 'sparkles' => 'تنظيف',
            'wrench_screwdriver' => 'ورشة', 'wrench' => 'صيانة', 'paint_brush' => 'دهان',
            'heart' => 'رعاية', 'gift' => 'مناسبات', 'cake' => 'عيد ميلاد',
            'user_group' => 'اجتماع', 'users' => 'مجموعة', 'shopping_bag' => 'تسوق',
            'shopping_cart' => 'سوق', 'briefcase' => 'عمل', 'printer' => 'طباعة',
            'map' => 'مساحة', 'globe_alt' => 'العالم', 'swatch' => 'ألوان',
            'banknotes' => 'مالية', 'shield_check' => 'أمان',
        ];
        $english = str_replace('_', ' ', $name);

        // Keep every icon searchable by its original name; translate common room
        // concepts without hiding icons for future room/property definitions.
        return isset($arabic[$name]) && app()->getLocale() !== 'en'
            ? $arabic[$name].' - '.$english : ucfirst($english);
    }

    public static function options(): array
    {
        return collect(array_keys(self::all()))->mapWithKeys(fn (string $key): array => [
            $key => self::label($key),
        ])->all();
    }

    public static function htmlOptions(?string $current = null): array
    {
        $options = self::options();
        if (filled($current) && ! array_key_exists($current, $options)) {
            $options[$current] = self::label($current);
        }

        return collect($options)->mapWithKeys(fn (string $label, string $key): array => [
            $key => '<span style="display:inline-flex;align-items:center;gap:8px"><span aria-hidden="true" style="display:inline-block;flex-shrink:0;width:24px;height:24px;background:currentColor;mask:url(\''.e(self::url($key)).'\') center/contain no-repeat"></span>'.e($label).'</span>',
        ])->all();
    }
}
