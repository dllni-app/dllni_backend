<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\RelationManagers;

use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class OrderDisputesRelationManager extends RelationManager
{
    protected static string $relationship = 'disputes';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.operations.disputes');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryOrderResource::canView($ownerRecord) && DeliveryDisputeResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('ticket_number')->label(__('delivery_admin.operations.ticket'))
                ->url(fn ($record): ?string => DeliveryDisputeResource::canView($record) ? DeliveryDisputeResource::getUrl('view', ['record' => $record]) : null),
            TextColumn::make('status')->label(__('delivery_admin.operations.status'))->badge()
                ->formatStateUsing(fn ($state): string => $state?->label() ?? '—'),
            TextColumn::make('created_at')->label(__('delivery_admin.operations.time'))->dateTime('Y-m-d H:i'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
