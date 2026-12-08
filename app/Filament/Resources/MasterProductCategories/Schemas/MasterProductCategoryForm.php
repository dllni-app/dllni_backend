<?php

declare(strict_types=1);

namespace App\Filament\Resources\MasterProductCategories\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

final class MasterProductCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('supermarket_admin.form.master_category_name'))
                    ->required()
                    ->maxLength(255),
                Textarea::make('description')
                    ->label(__('supermarket_admin.form.description'))
                    ->columnSpanFull()
                    ->rows(3)
                    ->maxLength(65535)
                    ->helperText(__('supermarket_admin.form.master_category_description_help')),
                Toggle::make('is_active')
                    ->label(__('supermarket_admin.form.is_active'))
                    ->default(true),
            ]);
    }
}
