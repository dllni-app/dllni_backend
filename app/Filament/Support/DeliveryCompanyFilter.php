<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Modules\Delivery\Models\DeliveryCompany;

final class DeliveryCompanyFilter
{
    public static function resolve(string $value): ?DeliveryCompany
    {
        if ($value === '') {
            return null;
        }

        abort_unless(ctype_digit($value) && (int) $value > 0, 404);

        return DeliveryCompany::query()->findOrFail((int) $value);
    }

    public static function options(string $search, ?DeliveryCompany $selected): array
    {
        $options = DeliveryCompany::query()
            ->when(trim($search) !== '', fn ($query) => $query->where('name', 'like', '%'.mb_substr(trim($search), 0, 100).'%'))
            ->orderBy('name')->orderBy('id')->limit(100)->pluck('name', 'id')->all();

        if ($selected !== null) {
            $options[$selected->id] = $selected->name;
        }

        return $options;
    }
}
