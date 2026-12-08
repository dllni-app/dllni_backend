<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantDisputes\RelationManagers;

use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class RestaurantDisputeMessagesRelationManager extends RelationManager
{
    protected static string $relationship = 'messages';

    protected static ?string $title = 'محادثة النزاع';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return RestaurantOrderDisputeResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('sender.name')->label('المرسل')->placeholder('—'),
            TextColumn::make('body')->label('الرسالة')->wrap(),
            TextColumn::make('created_at')->label('الوقت')->dateTime('Y-m-d H:i'),
        ])->defaultSort('id', 'asc')->paginationPageOptions([10, 25, 50]);
    }
}
