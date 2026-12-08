<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\RelationManagers;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Support\AdminDeliveryLabels;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class OrderEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.operations.timeline');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryOrderResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('created_at')->label(__('delivery_admin.operations.time'))->dateTime('Y-m-d H:i:s'),
            TextColumn::make('from_status')->label(__('delivery_admin.operations.previous_status'))
                ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::orderStatus($state))->placeholder('—'),
            TextColumn::make('to_status')->label(__('delivery_admin.operations.status'))->badge()
                ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::orderStatus($state)),
            TextColumn::make('actor_type')->label(__('delivery_admin.operations.actor'))
                ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::actorType($state))
                ->description(fn ($record): ?string => $record->actor_id === null ? null : __('delivery_admin.operations.actor_reference', ['id' => $record->actor_id]))
                ->placeholder(__('delivery_admin.operations.actor_unknown')),
            TextColumn::make('note')->label(__('delivery_admin.operations.reason'))->wrap()
                ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::note($state))->placeholder('—'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
