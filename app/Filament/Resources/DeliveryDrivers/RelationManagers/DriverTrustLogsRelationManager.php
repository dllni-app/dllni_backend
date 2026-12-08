<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDrivers\RelationManagers;

use App\Filament\Support\AdminDeliveryAccess;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class DriverTrustLogsRelationManager extends RelationManager
{
    protected static string $relationship = 'trustLogs';

    protected static ?string $title = 'سجل الثقة';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return AdminDeliveryAccess::allows('platform_delivery_operations.view');
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reason')->label('السبب'),
            TextColumn::make('score_delta')->label('التغيير'),
            TextColumn::make('score_after')->label('النقاط بعد التغيير'),
            TextColumn::make('created_at')->label('الوقت')->dateTime('Y-m-d H:i'),
        ])->defaultSort('created_at', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
