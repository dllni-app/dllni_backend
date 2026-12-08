<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDisputes\RelationManagers;

use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class DisputeMessagesRelationManager extends RelationManager
{
    protected static string $relationship = 'messages';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.operations.messages');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryDisputeResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('sender.name')->label(__('delivery_admin.operations.sender'))->placeholder('—'),
            TextColumn::make('body')->label(__('delivery_admin.operations.message'))->wrap(),
            TextColumn::make('created_at')->label(__('delivery_admin.operations.time'))->dateTime('Y-m-d H:i:s'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
