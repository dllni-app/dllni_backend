<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmCoupons\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

final class SmCouponsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('store.name')->label(__('supermarket_admin.stores'))->searchable()->sortable()->placeholder('—'),
                TextColumn::make('code')->label(__('supermarket_admin.form.code'))->searchable()->sortable(),
                TextColumn::make('effective_status')->label('الحالة')->badge()->state(fn ($record) => ! $record->is_active ? 'متوقف' : ($record->ends_at?->isPast() ? 'منتهٍ' : ($record->starts_at?->isFuture() ? 'مجدول' : 'نشط'))),
                TextColumn::make('discount_display')->label('الخصم')->state(fn ($record) => $record->type === 'percentage' ? ($record->percent ?? $record->value).'%' : \App\Filament\Support\ArabicDashboardLabels::money($record->value)),
                TextColumn::make('starts_at')->label(__('supermarket_admin.form.starts_at'))->dateTime('Y-m-d H:i')->placeholder('—')->sortable(),
                TextColumn::make('ends_at')->label(__('supermarket_admin.form.ends_at'))->dateTime('Y-m-d H:i')->placeholder('—')->sortable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('store'))
            ->filters([
                SelectFilter::make('store_id')
                    ->relationship('store', 'name')
                    ->label(__('supermarket_admin.stores'))
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
