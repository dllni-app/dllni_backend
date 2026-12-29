<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class RestaurantOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    protected static ?string $title = 'طلبات المطاعم';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('restaurant:id,name'))
            ->columns([
                TextColumn::make('order_number')
                    ->label('رقم الطلب')
                    ->searchable()
                    ->url(fn ($record): ?string => OrderResource::canView($record)
                        ? OrderResource::getUrl('view', ['record' => $record])
                        : null),
                TextColumn::make('restaurant.name')
                    ->label('المطعم')
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => is_object($state) && method_exists($state, 'label') ? (string) $state->label() : (string) ($state ?? '—')),
                TextColumn::make('total_amount')
                    ->label('الإجمالي')
                    ->formatStateUsing(fn ($state): string => is_numeric($state) ? number_format((float) $state, 0).' ل.س' : '—'),
                TextColumn::make('created_at')
                    ->label('تاريخ الطلب')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginationPageOptions([10, 25, 50]);
    }
}
