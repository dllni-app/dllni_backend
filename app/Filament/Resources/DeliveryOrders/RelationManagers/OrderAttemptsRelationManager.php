<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\RelationManagers;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Support\AdminDeliveryLabels;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class OrderAttemptsRelationManager extends RelationManager
{
    protected static string $relationship = 'assignmentAttempts';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.operations.attempts');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryOrderResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('attempt_no')->label(__('delivery_admin.operations.attempt')),
            TextColumn::make('driver.first_name')->label(__('delivery_admin.operations.driver'))->placeholder('—'),
            TextColumn::make('status')->label(__('delivery_admin.operations.status'))->badge()
                ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::attemptStatus($state)),
            TextColumn::make('offered_at')->label(__('delivery_admin.operations.offered'))->dateTime('Y-m-d H:i')->placeholder('—'),
            TextColumn::make('expires_at')->label(__('delivery_admin.operations.expires'))->dateTime('Y-m-d H:i')->placeholder('—'),
            TextColumn::make('responded_at')->label(__('delivery_admin.operations.responded'))->dateTime('Y-m-d H:i')->placeholder('—'),
            TextColumn::make('reject_reason')->label(__('delivery_admin.operations.reason'))->wrap()
                ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::note($state))->placeholder('—'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
