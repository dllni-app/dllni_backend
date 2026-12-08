<?php

declare(strict_types=1);

namespace App\Filament\Resources\MasterProductCategories\Pages;

use App\Filament\Resources\MasterProductCategories\MasterProductCategoryResource;
use Filament\Resources\Pages\CreateRecord;
use App\Models\MasterProductCategory;
use Illuminate\Support\Str;

final class CreateMasterProductCategory extends CreateRecord
{
    protected static string $resource = MasterProductCategoryResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $base = Str::slug($data['name']) ?: 'category';
        $data['slug'] = Str::limit($base, 210, '').'-'.Str::lower(Str::random(12));
        $data['sort_order'] = ((int) MasterProductCategory::query()->max('sort_order')) + 1;

        return $data;
    }
}
