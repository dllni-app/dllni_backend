<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDrivers\RelationManagers;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Support\AdminDeliveryLabels;
use App\Filament\Support\AdminDeliveryAccess;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class DriverOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    protected static ?string $title = 'طلبات التوصيل';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return AdminDeliveryAccess::allows('platform_delivery_operations.view');
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order_number')->label('الطلب')->searchable()
                ->url(fn ($record): ?string => DeliveryOrderResource::canView($record) ? DeliveryOrderResource::getUrl('view', ['record' => $record]) : null),
            TextColumn::make('status')->label('الحالة')->badge()->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::orderStatus($state)),
            TextColumn::make('created_at')->label('الوقت')->dateTime('Y-m-d H:i'),
        ])->defaultSort('created_at', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
