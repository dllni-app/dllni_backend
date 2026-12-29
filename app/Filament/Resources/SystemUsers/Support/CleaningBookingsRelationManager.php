<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class CleaningBookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'cleaningBookings';

    protected static ?string $title = 'طلبات التنظيف';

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
                ->url(fn ($record): ?string => CleaningBookingResource::canView($record)
                    ? CleaningBookingResource::getUrl('view', ['record' => $record])
                    : null),
            TextColumn::make('status')
                ->label('الحالة')
                ->badge()
                ->formatStateUsing(fn ($state): string => is_object($state) && method_exists($state, 'label') ? (string) $state->label() : (string) ($state ?? '—')),
            TextColumn::make('total_price')
                ->label('المبلغ')
                ->formatStateUsing(fn ($state): string => is_numeric($state) ? number_format((float) $state, 0).' ل.س' : '—'),
            TextColumn::make('scheduled_date')
                ->label('تاريخ التنفيذ')
                ->date('Y-m-d')
                ->placeholder('—'),
            TextColumn::make('created_at')
                ->label('تاريخ الطلب')
                ->dateTime('Y-m-d H:i')
                ->sortable(),
        ])->defaultSort('created_at', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
