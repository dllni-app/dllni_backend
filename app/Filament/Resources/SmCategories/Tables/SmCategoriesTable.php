<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmCategories\Tables;

use App\Filament\Support\AdminBooleanStatus;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

final class SmCategoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('store.name')
                    ->label(__('supermarket_admin.stores'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(__('supermarket_admin.form.category_name'))
                    ->searchable()
                    ->sortable(),
                AdminBooleanStatus::column('is_active')
                    ->label(__('supermarket_admin.form.is_active')),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('store'))
            ->filters([
                SelectFilter::make('store_id')
                    ->relationship('store', 'name')
                    ->label(__('supermarket_admin.stores'))
                    ->searchable()
                    ->preload(),
                SelectFilter::make('is_active')
                    ->label(__('supermarket_admin.form.is_active'))
                    ->options([
                        1 => __('supermarket_admin.enums.boolean.yes'),
                        0 => __('supermarket_admin.enums.boolean.no'),
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultSort('name');
    }
}
