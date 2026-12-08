<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmCategories\Schemas;

use App\Filament\Support\AdminBooleanStatus;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

final class SmCategoryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('store.name')->label(__('supermarket_admin.stores')),
            TextEntry::make('name')->label(__('supermarket_admin.form.category_name')),
            AdminBooleanStatus::entry('is_active')->label(__('supermarket_admin.form.is_active')),
            TextEntry::make('description')->label(__('supermarket_admin.form.description'))->placeholder('—')->columnSpanFull(),
        ]);
    }
}
