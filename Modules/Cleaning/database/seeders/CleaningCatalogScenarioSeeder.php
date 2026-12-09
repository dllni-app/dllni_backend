<?php

declare(strict_types=1);

namespace Modules\Cleaning\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningSpecialService;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;

final class CleaningCatalogScenarioSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedMaterialCatalog();
        $this->seedSpecialServiceCatalog();
        $this->seedEventCatalog();
        $this->seedV3MaterialsReviewDraft();
    }

    private function seedMaterialCatalog(): void
    {
        if (! Schema::hasTable('cleaning_material_units')) {
            return;
        }

        $units = [
            ['name' => 'ملليلتر', 'code' => 'ml', 'symbol' => 'مل'],
            ['name' => 'لتر', 'code' => 'liter', 'symbol' => 'ل'],
            ['name' => 'غرام', 'code' => 'gram', 'symbol' => 'غ'],
            ['name' => 'كيلوغرام', 'code' => 'kg', 'symbol' => 'كغ'],
            ['name' => 'قطعة', 'code' => 'piece', 'symbol' => 'قطعة'],
            ['name' => 'عبوة', 'code' => 'pack', 'symbol' => 'عبوة'],
        ];
        foreach ($units as $unit) {
            DB::table('cleaning_material_units')->updateOrInsert(
                ['code' => $unit['code']],
                $unit + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $unitIds = DB::table('cleaning_material_units')->pluck('id', 'code');

        $types = [
            ['name' => 'منظف أرضيات', 'unit' => 'pack', 'price' => 12000, 'category' => 'cleaners'],
            ['name' => 'مطهر أسطح', 'unit' => 'liter', 'price' => 18000, 'category' => 'disinfectants'],
            ['name' => 'منظف زجاج', 'unit' => 'liter', 'price' => 14000, 'category' => 'cleaners'],
            ['name' => 'مزيل دهون', 'unit' => 'liter', 'price' => 22000, 'category' => 'cleaners'],
            ['name' => 'مبيض كلور', 'unit' => 'liter', 'price' => 9000, 'category' => 'disinfectants'],
            ['name' => 'أكياس نفايات', 'unit' => 'pack', 'price' => 6500, 'category' => 'supplies'],
            ['name' => 'قماش مايكروفايبر', 'unit' => 'piece', 'price' => 4500, 'category' => 'supplies'],
            ['name' => 'إسفنج تنظيف', 'unit' => 'piece', 'price' => 2500, 'category' => 'supplies'],
            ['name' => 'قفازات تنظيف', 'unit' => 'pack', 'price' => 16000, 'category' => 'supplies'],
            ['name' => 'منظف سجاد ومفروشات', 'unit' => 'liter', 'price' => 18000, 'category' => 'cleaners'],
        ];

        foreach ($types as $type) {
            DB::table('cleaning_material_types')->updateOrInsert(
                ['name' => $type['name']],
                [
                    'cleaning_material_unit_id' => $unitIds[$type['unit']],
                    'price_per_unit' => $type['price'],
                    ...((Schema::hasColumn('cleaning_material_types', 'icon_key'))
                        ? ['icon_key' => self::materialIcons()[$type['name']] ?? 'hero_sparkles'] : []),
                    ...((Schema::hasColumn('cleaning_material_types', 'category_key'))
                        ? ['category_key' => $type['category'] ?? 'other'] : []),
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }        if (! Schema::hasTable('cleaning_materials')) {
            return;
        }

        $typeIds = DB::table('cleaning_material_types')->pluck('id', 'name');
        $materials = [
            ['فلاش منظف أرضيات ليمون 2 لتر', 'منظف أرضيات', 48, 10],
            ['ديتول مطهر أسطح 1 لتر', 'مطهر أسطح', 36, 8],
            ['منظف زجاج احترافي 750 مل', 'منظف زجاج', 42, 10],
            ['مزيل دهون للمطابخ 1 لتر', 'مزيل دهون', 28, 7],
            ['مبيض كلور 2 لتر', 'مبيض كلور', 30, 8],
            ['أكياس نفايات كبيرة - 20 كيس', 'أكياس نفايات', 60, 15],
            ['قماش مايكروفايبر أزرق', 'قماش مايكروفايبر', 80, 20],
            ['إسفنج مزدوج الاستخدام', 'إسفنج تنظيف', 100, 25],
            ['قفازات نيتريل - 50 زوج', 'قفازات تنظيف', 24, 6],
            // Additional stock lots exercise allocation across products of the same type.
            ['مطهر أسطح احتياطي', 'مطهر أسطح', 2, 3],
            ['منظف زجاج احتياطي', 'منظف زجاج', 0, 2],
            ['مزيل دهون احتياطي', 'مزيل دهون', 12, 3],
            ['شامبو السجاد والمفروشات 5 لتر', 'منظف سجاد ومفروشات', 40, 8],
            ['شامبو مفروشات احتياطي', 'منظف سجاد ومفروشات', 6, 5],
        ];

        foreach ($materials as [$name, $typeName, $stock, $threshold]) {
            DB::table('cleaning_materials')->updateOrInsert(
                ['name' => $name],
                [
                    'cleaning_material_type_id' => $typeIds[$typeName],
                    'stock_quantity' => $stock,
                    'low_stock_threshold' => $threshold,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }

        if (Schema::hasTable('cleaning_material_type_quantity_rules')) {
            $this->seedMaterialTypeRules($typeIds);
        }
    }

    public static function materialIcons(): array
    {
        return [
            'منظف أرضيات' => 'hero_squares_2x2', 'مطهر أسطح' => 'hero_beaker',
            'منظف زجاج' => 'hero_window', 'مزيل دهون' => 'hero_sparkles',
            'مبيض كلور' => 'hero_beaker', 'أكياس نفايات' => 'hero_trash',
            'قماش مايكروفايبر' => 'hero_rectangle_group', 'إسفنج تنظيف' => 'hero_cube',
            'قفازات تنظيف' => 'hero_hand_raised', 'منظف سجاد ومفروشات' => 'living_room',
        ];
    }

    public static function specialServiceIcons(): array
    {
        return [
            'oven-interior' => 'hero_fire', 'fridge-interior' => 'hero_archive_box',
            'sofa-steam' => 'living_room', 'carpet-wash' => 'hero_rectangle_group',
            'window-cleaning' => 'hero_window', 'post-renovation' => 'hero_paint_brush',
        ];
    }

    public static function materialTypeRules(): array
    {
        $rules = [
            ['منظف أرضيات', 'living_room', 'medium', 'regular', 1],
            ['منظف أرضيات', 'living_room', 'large', 'regular', 2],
            ['مطهر أسطح', 'bathroom', null, 'regular', 0.5],
            ['منظف زجاج', 'living_room', null, 'regular', 0.5],
            ['مزيل دهون', 'kitchen', null, 'regular', 0.5],
            ['مبيض كلور', 'bathroom', null, 'deep', 0.5],
            ['أكياس نفايات', null, null, 'regular', 1],
            ['قماش مايكروفايبر', null, null, 'regular', 1],
            ['إسفنج تنظيف', 'kitchen', null, 'regular', 1],
            ['قفازات تنظيف', null, null, 'regular', 1],
        ];

        // Explicit demo quantities are in the canonical material unit. Do not
        // invent a default for administrator-created material types.
        $defaults = [
            'منظف أرضيات' => 1,
            'مطهر أسطح' => 0.5,
            'منظف زجاج' => 0.5,
            'مزيل دهون' => 0.5,
            'مبيض كلور' => 0.5,
            'أكياس نفايات' => 1,
            'قماش مايكروفايبر' => 1,
            'إسفنج تنظيف' => 1,
            'قفازات تنظيف' => 1,
            'منظف سجاد ومفروشات' => 0.5,
        ];
        $explicitDefaults = collect($rules)->filter(fn (array $rule): bool => $rule[1] === null && $rule[2] === null)->pluck(0);
        foreach ($defaults as $typeName => $quantity) {
            if (! $explicitDefaults->contains($typeName)) {
                $rules[] = [$typeName, null, null, 'regular', $quantity];
            }
        }
        return $rules;
    }

    private function seedMaterialTypeRules($typeIds): void
    {
        foreach (self::materialTypeRules() as [$typeName, $roomType, $roomSize, $mode, $quantity]) {
            DB::table('cleaning_material_type_quantity_rules')->updateOrInsert(
                [
                    'cleaning_material_type_id' => $typeIds[$typeName],
                    'room_type' => $roomType,
                    'room_size' => $roomSize,
                    'cleaning_mode' => $mode,
                ],
                [
                    'quantity_per_room' => $quantity,
                    'is_active' => true,
                    'requires_admin_resolution' => false,
                    'migration_conflict' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function seedV3MaterialsReviewDraft(): void
    {
        // Demo review data only. Never auto-publish a commercial catalog or
        // modify the immutable QA fixture used by contract tests.
        if (! app()->environment('local') || ! Schema::hasTable('cleaning_v3_catalog_tariff_rules')) {
            return;
        }
        DB::transaction(function (): void {
            $key = 'a1aad1a0-0000-4000-8000-000000000004';
            $existing = CleaningV3CatalogVersion::query()->where('version_key', $key)->lockForUpdate()->first();
            $note = 'Local demo only: complete V3 cleaning catalog; not approved for commercial publication.';
            if ($existing !== null) {
                // Never overwrite an edited or published catalog in a normal seed.
                return;
            }
            $draft = new CleaningV3CatalogVersion([
                'title' => 'كتالوج التنظيف — بيانات العرض V3',
                'notes' => $note,
            ]);
            $draft->version_key = $key;
            $draft->save();

            $order = 0;
            $propertyKeys = [];
            foreach (CleaningHomeType::query()->active()->forSection(CleaningHomeType::SECTION_PROPERTY)
                ->orderBy('sort_order')->get() as $property) {
                $key = 'property.'.$property->code;
                $propertyKeys[] = $key;
                $draft->items()->create([
                    'item_key' => $key, 'source_type' => 'property', 'source_id' => $property->id,
                    'label_ar' => $property->title, 'measurement_mode' => 'fixed',
                    'required' => false, 'is_enabled' => true, 'sort_order' => ++$order,
                ]);
            }
            if ($propertyKeys === []) {
                throw new \RuntimeException('Cleaning demo property definitions are missing.');
            }
            foreach (CleaningRoomType::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get() as $room) {
                foreach (['small' => 'صغيرة', 'medium' => 'متوسطة', 'large' => 'كبيرة'] as $size => $label) {
                    $tariffs = [];
                    foreach (['regular', 'deep'] as $mode) {
                        $minutes = (int) ($room->suggested_minutes_by_size[$size][$mode] ?? 0);
                        $rate = (float) $room->{$mode.'_hourly_rate'};
                        if ($minutes <= 0 || $rate <= 0) {
                            continue 2;
                        }
                        $tariffs[$mode] = [number_format($rate * $minutes / 60, 2, '.', ''), $minutes];
                    }
                    $item = $draft->items()->create([
                        'item_key' => 'room.'.$room->code.'.'.$size,
                        'source_type' => 'room', 'source_id' => $room->id,
                        'label_ar' => $room->name.' - '.$label,
                        'measurement_mode' => 'count', 'required' => false, 'is_enabled' => true,
                        'input_rules' => ['min' => 1, 'max' => 10, 'step' => 1, 'materialRoomSize' => $size, 'propertyKeys' => $propertyKeys],
                        'sort_order' => ++$order,
                    ]);
                    foreach ($tariffs as $mode => [$price, $minutes]) {
                        $item->tariffRules()->create([
                            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
                            'quantity_min' => '1', 'quantity_max' => '11', 'unit_price' => $price,
                            'unit_effort_minutes' => (string) $minutes, 'is_enabled' => true,
                        ]);
                    }
                }
            }

            foreach (CleaningMaterialType::query()->where('is_active', true)->whereHas('unit', fn ($query) => $query->where('is_active', true))->with('unit')->orderBy('id')->get() as $type) {
                $draft->items()->create([
                    'item_key' => 'material.type-'.$type->id, 'source_type' => 'material', 'source_id' => $type->id,
                    'label_ar' => $type->name.' ('.$type->unit->name.')',
                    'measurement_mode' => 'fixed', 'required' => false, 'is_enabled' => true,
                    'input_rules' => ['materialSupply' => true],
                    'sort_order' => ++$order,
                ]);
            }

            $this->seedSpecialServicesAndEquipment($draft, $propertyKeys, $order);
            $this->seedEventReviewItems($draft, $propertyKeys, $order);
            $this->seedHourlyReviewItem($draft);
            $issues = app(CleaningV3AdminCatalogPublication::class)->issues($draft);
            if ($issues !== []) {
                throw new \RuntimeException('Invalid V3 demo catalog: '.implode(', ', $issues));
            }
        }, 3);
    }

    private function seedSpecialServicesAndEquipment(CleaningV3CatalogVersion $draft, array $propertyKeys, int &$order): void
    {
        // Demo tariff amounts in SYP; equipment fee is calculated independently
        // by the server and included in the prepaid total.
        $prices = ['oven-interior' => 35000, 'fridge-interior' => 30000,
            'sofa-steam' => 18000, 'carpet-wash' => 9000,
            'window-cleaning' => 12000, 'post-renovation' => 15000];
        $quantities = self::specialServiceMaterialQuantities();
        $typeIds = CleaningMaterialType::query()->pluck('id', 'name');
        foreach (CleaningSpecialService::query()->where('is_active', true)->orderBy('id')->get() as $service) {
            $price = $prices[$service->slug] ?? null;
            if ($price === null) {
                continue;
            }
            $materialRows = [];
            foreach ($quantities[$service->slug] as $typeName => $quantity) {
                $materialRows[] = ['materialTypeId' => (int) $typeIds[$typeName], 'quantityPerUnit' => $quantity];
            }
            $area = $service->pricing_unit === 'sqm';
            $max = $area ? 120 : 20;
            $item = $draft->items()->create([
                'item_key' => 'service.'.$service->slug, 'source_type' => 'special_service',
                'source_id' => $service->id, 'label_ar' => $service->name,
                'measurement_mode' => $area ? 'sqm' : 'piece', 'required' => false,
                'is_enabled' => true, 'sort_order' => ++$order,
                'input_rules' => ['componentId' => $area ? 'numeric' : 'stepper',
                    'min' => 1, 'max' => $max, 'step' => 1, 'propertyKeys' => $propertyKeys,
                    'materialServiceQuantities' => $materialRows],
            ]);
            foreach (['regular', 'deep'] as $mode) {
                $item->tariffRules()->create([
                    'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
                    'quantity_min' => 1, 'quantity_max' => $max + 1,
                    'unit_price' => $mode === 'deep' ? $price * 1.25 : $price,
                    'unit_effort_minutes' => max(1, $service->estimated_duration_minutes),
                    'is_enabled' => true,
                ]);
            }
        }
        $pools = [
            ['STEAM', 'ماكينة بخار احترافية', 15000, ['service.sofa-steam']],
            ['CARPET', 'ماكينة غسيل السجاد', 18000, ['service.carpet-wash']],
            ['LADDER', 'سلم ألمنيوم', 5000, ['service.window-cleaning']],
            ['WDV', 'مكنسة رطب وجاف', 10000, ['service.post-renovation']],
        ];
        foreach ($pools as [$code, $label, $price, $services]) {
            $assets = CleaningSpecialServiceEquipment::query()->where('asset_code', 'like', 'EQ-'.$code.'-%')
                ->where('is_active', true)->orderBy('asset_code')->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($assets === []) {
                throw new \RuntimeException('Missing demo equipment pool: '.$code);
            }
            $primary = array_shift($assets);
            $draft->items()->create([
                'item_key' => 'equipment.'.strtolower($code), 'source_type' => 'equipment',
                'source_id' => $primary, 'label_ar' => $label, 'measurement_mode' => 'piece',
                'required' => false, 'is_enabled' => true, 'sort_order' => ++$order,
                'input_rules' => ['componentId' => 'stepper', 'equipmentAssetIds' => $assets,
                    'equipmentUnitPriceSyp' => (string) $price, 'equipmentServiceKeys' => $services],
            ]);
        }
    }

    public static function specialServiceMaterialQuantities(): array
    {
        return [
            'oven-interior' => ['مزيل دهون' => 0.5, 'إسفنج تنظيف' => 1],
            'fridge-interior' => ['مطهر أسطح' => 0.5, 'قماش مايكروفايبر' => 1],
            'sofa-steam' => ['منظف سجاد ومفروشات' => 0.5],
            // Per-square-meter coefficients are actual consumption rates;
            // keep them proportional rather than inflating every square meter.
            'carpet-wash' => ['منظف سجاد ومفروشات' => 0.080],
            'window-cleaning' => ['منظف زجاج' => 0.5],
            'post-renovation' => ['منظف أرضيات' => 0.025, 'أكياس نفايات' => 0.050],
        ];
    }

    private function seedEventReviewItems(CleaningV3CatalogVersion $draft, array $propertyKeys, int &$order): void
    {
        foreach (CleaningEventType::query()->where('is_active', true)->orderBy('id')->get() as $event) {
            $item = $draft->items()->create([
                'item_key' => 'event.'.$event->slug, 'source_type' => 'event_type', 'source_id' => $event->id,
                'label_ar' => $event->name, 'measurement_mode' => 'hour', 'required' => false,
                'is_enabled' => true, 'sort_order' => ++$order,
                'input_rules' => ['componentId' => 'numeric', 'min' => 1, 'max' => 470, 'step' => 0.5,
                    'propertyKeys' => $propertyKeys],
            ]);
            $item->tariffRules()->create([
                'rule_key' => 'regular', 'cleaning_mode' => 'regular', 'scope_key' => 'whole',
                'quantity_min' => 1, 'quantity_max' => 471, 'unit_price' => 30000,
                'unit_effort_minutes' => 60, 'is_enabled' => true,
            ]);
        }
    }

    private function seedHourlyReviewItem(CleaningV3CatalogVersion $draft): void
    {
        if ($draft->status !== CleaningV3CatalogVersion::DRAFT
            || $draft->items()->where('source_type', 'hourly_worker')->exists()
            || $draft->items()->where('item_key', 'hourly.worker')->exists()) {
            return;
        }
        $policy = \Modules\Cleaning\Models\CleaningBillingPolicy::query()
            ->where('billing_mode', 'full_booked_time')->where('is_active', true)
            ->orderByDesc('is_default')->orderBy('id')->first();
        $rate = \App\Models\CleaningFinancialSetting::query()->value('extension_rate_per_30_minutes');
        if ($policy === null || ! is_numeric($rate) || (float) $rate <= 0) {
            return;
        }
        // Review fixture only: derive the demonstration worker-hour rate
        // from the existing timed V3 half-hour rate. Never auto-publish.
        $item = $draft->items()->create([
            'item_key' => 'hourly.worker', 'source_type' => 'hourly_worker', 'source_id' => $policy->id,
            'label_ar' => 'عامل بالساعة', 'label_en' => 'Hourly worker',
            'measurement_mode' => 'hour', 'required' => false, 'is_enabled' => true,
            'input_rules' => ['componentId' => 'numeric', 'min' => 1, 'max' => 160, 'step' => 0.5],
            'sort_order' => ((int) $draft->items()->max('sort_order')) + 1,
        ]);
        $item->tariffRules()->create([
            'rule_key' => 'regular', 'cleaning_mode' => 'regular', 'scope_key' => 'whole',
            'quantity_min' => '1', 'quantity_max' => '161', 'unit_price' => bcmul((string) $rate, '2', 2),
            'unit_effort_minutes' => '60.00', 'is_enabled' => true,
        ]);
    }

    private function seedSpecialServiceCatalog(): void
    {
        if (! Schema::hasTable('cleaning_special_service_categories')) {
            return;
        }

        $categories = [
            ['name' => 'تنظيف المطابخ والأجهزة', 'slug' => 'kitchen-appliances', 'sort_order' => 10],
            ['name' => 'المفروشات والسجاد', 'slug' => 'upholstery-carpets', 'sort_order' => 20],
            ['name' => 'الزجاج والواجهات', 'slug' => 'glass-facades', 'sort_order' => 30],
            ['name' => 'تنظيف ما بعد الصيانة', 'slug' => 'post-maintenance', 'sort_order' => 40],
        ];

        foreach ($categories as $category) {
            DB::table('cleaning_special_service_categories')->updateOrInsert(
                ['slug' => $category['slug']],
                $category + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $levels = [
            ['نظيف نسبياً', 'light', 1.00, 10],
            ['اتساخ عادي', 'normal', 1.15, 20],
            ['اتساخ شديد', 'heavy', 1.40, 30],
            ['اتساخ شديد جداً', 'very-heavy', 1.75, 40],
        ];

        foreach ($levels as [$name, $slug, $multiplier, $order]) {
            DB::table('cleaning_dirtiness_levels')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'price_multiplier' => $multiplier, 'sort_order' => $order, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            );
        }        $categoryIds = DB::table('cleaning_special_service_categories')->pluck('id', 'slug');
        $services = [
            ['تنظيف الفرن من الداخل', 'oven-interior', 'kitchen-appliances', 'piece', 85, 75],
            ['تنظيف الثلاجة من الداخل', 'fridge-interior', 'kitchen-appliances', 'piece', 70, 60],
            ['غسيل الكنبايات بالبخار', 'sofa-steam', 'upholstery-carpets', 'seat', 35, 30],
            // Duration is minutes per pricing unit. For square metres, 20 minutes
            // per m² made a 31 m² carpet appear to take over ten hours by itself.
            ['غسيل السجاد', 'carpet-wash', 'upholstery-carpets', 'sqm', 22, 2],
            ['تنظيف النوافذ', 'window-cleaning', 'glass-facades', 'piece', 18, 15],
            ['تنظيف ما بعد الدهان والصيانة', 'post-renovation', 'post-maintenance', 'sqm', 30, 5],
        ];

        foreach ($services as [$name, $slug, $category, $unit, $price, $duration]) {
            DB::table('cleaning_special_services')->updateOrInsert(
                ['slug' => $slug],
                [
                    'cleaning_special_service_category_id' => $categoryIds[$category],
                    'name' => $name,
                    'description' => 'خدمة احترافية تنفذ وفق مستوى الاتساخ ومتطلبات الموقع.',
                    ...((Schema::hasColumn('cleaning_special_services', 'icon_key'))
                        ? ['icon_key' => self::specialServiceIcons()[$slug]] : []),
                    'pricing_unit' => $unit,
                    'input_type' => 'quantity',
                    'unit_code' => $unit,
                    'base_unit_price' => $price,
                    'supports_dirtiness' => true,
                    'estimated_duration_minutes' => $duration,
                    'worker_pay_mode' => 'percentage',
                    'worker_pay_value' => 65,
                    'operating_cost_mode' => 'percentage',
                    'operating_cost_value' => 20,
                    'travel_fee_mode' => 'flat',
                    'travel_fee_value' => 10,
                    'requires_before_image' => in_array($slug, ['post-renovation', 'sofa-steam'], true),
                    'requires_after_image' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }

        if (Schema::hasTable('cleaning_special_service_equipment')) {
            $equipment = [
                ['ماكينة بخار احترافية', 'EQ-STEAM-001'],
                ['مكنسة رطب وجاف', 'EQ-WDV-001'],
                ['ماكينة غسيل سجاد ومفروشات', 'EQ-CARPET-001'],
                ['سلم ألمنيوم 4 درجات', 'EQ-LADDER-001'],
                ['ماكينة بخار احترافية', 'EQ-STEAM-002'],
                ['ماكينة بخار احترافية', 'EQ-STEAM-003'],
                ['مكنسة رطب وجاف', 'EQ-WDV-002'],
                ['مكنسة رطب وجاف', 'EQ-WDV-003'],
                ['ماكينة غسيل سجاد ومفروشات', 'EQ-CARPET-002'],
                ['ماكينة غسيل سجاد ومفروشات', 'EQ-CARPET-003'],
                ['سلم ألمنيوم 4 درجات', 'EQ-LADDER-002'],
                ['سلم ألمنيوم 4 درجات', 'EQ-LADDER-003'],
            ];

            foreach ($equipment as [$name, $code]) {
                DB::table('cleaning_special_service_equipment')->updateOrInsert(
                    ['asset_code' => $code],
                    [
                        'name' => $name,
                        'status' => match ($code) {
                            'EQ-WDV-003' => 'maintenance',
                            'EQ-STEAM-003' => 'broken',
                            default => 'available',
                        },
                        'buffer_before_minutes' => 15,
                        'buffer_after_minutes' => 20,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                );
            }
        }

        $serviceIds = DB::table('cleaning_special_services')->pluck('id', 'slug');
        $levelIds = DB::table('cleaning_dirtiness_levels')->pluck('id', 'slug');

        if (Schema::hasTable('cleaning_special_service_dirtiness_levels')) {
            foreach ($serviceIds as $serviceId) {
                foreach ($levelIds as $levelId) {
                    DB::table('cleaning_special_service_dirtiness_levels')->updateOrInsert(
                        ['cleaning_special_service_id' => $serviceId, 'cleaning_dirtiness_level_id' => $levelId],
                        ['created_at' => now(), 'updated_at' => now()],
                    );
                }
            }
        }
    }

    private function seedEventCatalog(): void
    {
        if (! Schema::hasTable('cleaning_event_types')) {
            return;
        }

        $events = [
            ['عشاء عائلي', 'family_dinner', 10],
            ['حفلة عيد ميلاد', 'birthday', 20],
            ['تجمع كبير', 'large_gathering', 30],
            ['عزاء', 'funeral', 40],
            ['مناسبة أخرى', 'other', 50],
        ];

        foreach ($events as [$name, $slug, $order]) {
            DB::table('cleaning_event_types')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'icon_key' => $slug, 'sort_order' => $order, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        if (! Schema::hasTable('cleaning_event_type_fields')) {
            return;
        }

        $eventIds = DB::table('cleaning_event_types')->pluck('id', 'slug');
        foreach ($eventIds as $slug => $eventId) {
            $fields = [
                ['guest_count', 'عدد الضيوف', 'number', true, 10],
                ['venue_type', 'نوع المكان', 'select', true, 20],
                ['special_notes', 'ملاحظات خاصة', 'textarea', false, 30],
            ];

            foreach ($fields as [$key, $label, $type, $required, $order]) {
                DB::table('cleaning_event_type_fields')->updateOrInsert(
                    ['cleaning_event_type_id' => $eventId, 'key' => $key],
                    [
                        'label' => $label,
                        'field_type' => $type,
                        'is_required' => $required,
                        'options' => $key === 'venue_type' ? json_encode(['home', 'hall', 'garden', 'office'], JSON_THROW_ON_ERROR) : null,
                        'sort_order' => $order,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                );
            }
        }
    }
}
