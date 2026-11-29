<?php

declare(strict_types=1);

namespace Modules\Cleaning\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Cleaning\Models\CleaningHomeType;

final class CleaningHomeTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->items() as $item) {
            $type = CleaningHomeType::query()
                ->withTrashed()
                ->updateOrCreate(
                    [
                        'section' => $item['section'],
                        'code' => $item['code'],
                    ],
                    [
                        'booking_value' => $item['booking_value'],
                        'title' => $item['title'],
                        'icon_key' => $item['booking_value'],
                        'sort_order' => $item['sort_order'],
                        'is_active' => true,
                    ],
                );

            if ($type->trashed()) {
                $type->restore();
            }
        }
    }

    /**
     * @return array<int, array{
     *     section: string,
     *     code: string,
     *     booking_value: string,
     *     title: string,
     *     sort_order: int
     * }>
     */
    private function items(): array
    {
        return [
            [
                'section' => CleaningHomeType::SECTION_PROPERTY,
                'code' => 'villa',
                'booking_value' => 'villa',
                'title' => 'فيلا دوبلكس',
                'sort_order' => 10,
            ],
            [
                'section' => CleaningHomeType::SECTION_PROPERTY,
                'code' => 'office',
                'booking_value' => 'office',
                'title' => 'مكتب',
                'sort_order' => 20,
            ],
            [
                'section' => CleaningHomeType::SECTION_PROPERTY,
                'code' => 'apartment',
                'booking_value' => 'apartment',
                'title' => 'شقة',
                'sort_order' => 30,
            ],
            [
                'section' => CleaningHomeType::SECTION_PROPERTY,
                'code' => 'studio',
                'booking_value' => 'studio',
                'title' => 'استديو',
                'sort_order' => 40,
            ],
        ];
    }
}
