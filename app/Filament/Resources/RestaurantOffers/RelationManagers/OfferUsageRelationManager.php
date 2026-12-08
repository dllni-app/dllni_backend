<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantOffers\RelationManagers;

use App\Filament\Resources\RestaurantOffers\RestaurantOfferResource;
use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class OfferUsageRelationManager extends RelationManager
{
    protected static string $relationship = 'promotionApplications';

    protected static ?string $title = 'سجل استخدام العرض';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return RestaurantOfferResource::canView($ownerRecord) && ! $ownerRecord->isProductDiscount();
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order_id')->label('رقم الطلب')
                ->url(fn ($record): ?string => OrderResource::canViewAny() ? OrderResource::getUrl('view', ['record' => $record->order_id]) : null),
            TextColumn::make('status')->label('الحالة'),
            TextColumn::make('discount_amount')->label('التوفير')->money(config('app.currency', 'SYP')),
            TextColumn::make('applied_at')->label('التاريخ')->dateTime('Y-m-d H:i'),
            TextColumn::make('rule_version')->label('إصدار القاعدة')->toggleable(isToggledHiddenByDefault: true),
        ])->defaultSort('applied_at', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
