<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDisputes\RelationManagers;

use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class DisputeTrustLogsRelationManager extends RelationManager
{
    protected static string $relationship = 'trustLogs';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.operations.trust_history');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryDisputeResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reason')->label(__('delivery_admin.operations.reason'))->wrap(),
            TextColumn::make('score_delta')->label(__('delivery_admin.operations.score_delta')),
            TextColumn::make('score_after')->label(__('delivery_admin.operations.score_after')),
            TextColumn::make('created_at')->label(__('delivery_admin.operations.time'))->dateTime('Y-m-d H:i:s'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
