<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmOrderDisputes\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Supermarket\Enums\SmDisputeStatus;

final class SmOrderDisputesTable
{
    public static function configure(Table $table): Table
    {
        $statusOptions = collect(SmDisputeStatus::cases())->mapWithKeys(
            fn (SmDisputeStatus $c) => [$c->value => __('supermarket_admin.enums.dispute_status.'.$c->value)]
        )->all();

        return $table
            ->columns([
                TextColumn::make('ticket_number')->label(__('supermarket_admin.form.ticket_number'))->searchable()->sortable(),
                TextColumn::make('order.order_number')->label(__('supermarket_admin.infolist.order_number'))->searchable()->placeholder('—'),
                TextColumn::make('order.store.name')->label('المتجر')->searchable()->placeholder('—'),
                TextColumn::make('order.customer.name')->label('العميل')->searchable()->placeholder('—'),
                TextColumn::make('reason')->label('السبب')->limit(60)->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('supermarket_admin.form.status'))
                    ->formatStateUsing(fn ($state) => $state ? __('supermarket_admin.enums.dispute_status.'.$state->value) : '—')
                    ->badge()
                    ->sortable(),
                TextColumn::make('created_at')->label(__('supermarket_admin.infolist.created_at'))->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['order.store', 'order.customer']))
            ->filters([
                SelectFilter::make('status')->label(__('supermarket_admin.form.status'))->options($statusOptions),
                Filter::make('requires_action')
                    ->label(__('supermarket_admin.filters.requires_action'))
                    ->query(fn (Builder $query): Builder => $query->whereIn('status', [SmDisputeStatus::Open->value, SmDisputeStatus::UnderReview->value])),
            ])
            ->recordActions([
                ViewAction::make(),
            ])->defaultSort('created_at', 'desc');
    }
}
