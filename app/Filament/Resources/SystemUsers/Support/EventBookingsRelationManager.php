<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\EventBookings\EventBookingResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class EventBookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'eventBookings';

    protected static ?string $title = 'حجوزات المناسبات';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('booking_number')
                ->label('رقم الحجز')
                ->searchable()
                ->url(fn ($record): ?string => EventBookingResource::canView($record)
                    ? EventBookingResource::getUrl('view', ['record' => $record])
                    : null),
            TextColumn::make('status')
                ->label('الحالة')
                ->badge()
                ->formatStateUsing(fn ($state): string => is_object($state) && method_exists($state, 'label') ? (string) $state->label() : (string) ($state ?? '—')),
            TextColumn::make('total_price')
                ->label('المبلغ')
                ->formatStateUsing(fn ($state): string => is_numeric($state) ? number_format((float) $state, 0).' ل.س' : '—'),
            TextColumn::make('created_at')
                ->label('التاريخ')
                ->dateTime('Y-m-d H:i')
                ->sortable(),
        ])->defaultSort('created_at', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
