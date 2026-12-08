<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmStores\Tables;

use App\Filament\Support\AdminBooleanStatus;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class SmStoresTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('supermarket_admin.stores'))->searchable()->sortable(),
                TextColumn::make('owner.name')->label(__('supermarket_admin.infolist.owner'))->searchable()->sortable()->placeholder('—'),
                TextColumn::make('trust_score')->label(__('supermarket_admin.infolist.trust_score'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('warning_count')->label(__('supermarket_admin.infolist.warning_count'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('average_rating')->label(__('supermarket_admin.infolist.average_rating'))->sortable(),
                TextColumn::make('total_reviews')->label(__('supermarket_admin.infolist.total_reviews'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('effective_status')->label('الحالة')->badge()
                    ->state(fn ($record): string => $record->suspension_until?->isFuture() ? 'معلق' : ($record->is_active ? 'نشط' : 'غير نشط'))
                    ->color(fn (string $state): string => match ($state) {'نشط' => 'success', 'معلق' => 'warning', default => 'gray'}),
                AdminBooleanStatus::column('is_featured')->label(__('supermarket_admin.form.is_featured'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('suspension_until')->label(__('supermarket_admin.form.suspension_until'))->dateTime('Y-m-d H:i')->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('owner'))
            ->filters([
                Filter::make('suspended')
                    ->label(__('supermarket_admin.queues.suspended_stores'))
                    ->query(fn (Builder $query): Builder => $query->where('suspension_until', '>', now())),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
