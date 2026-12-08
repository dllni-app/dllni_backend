<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\RelationManagers;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Resources\SupportCases\SupportCaseResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class OrderSupportCasesRelationManager extends RelationManager
{
    protected static string $relationship = 'supportCases';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.closure.support_cases');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryOrderResource::canView($ownerRecord) && SupportCaseResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('case_number')->label(__('delivery_admin.closure.case_reference'))
                ->url(fn ($record): ?string => SupportCaseResource::canView($record) ? SupportCaseResource::getUrl('view', ['record' => $record]) : null),
            TextColumn::make('kind')->label(__('delivery_admin.closure.kind'))->formatStateUsing(fn ($state) => $state?->label()),
            TextColumn::make('priority')->label(__('delivery_admin.closure.priority'))->badge()->formatStateUsing(fn ($state) => $state?->label()),
            TextColumn::make('status')->label(__('delivery_admin.operations.status'))->badge()->formatStateUsing(fn ($state) => $state?->label()),
            TextColumn::make('created_at')->label(__('delivery_admin.operations.time'))->dateTime('Y-m-d H:i'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
