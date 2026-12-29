<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningCustomerIncidents\CleaningCustomerIncidentResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class CleaningCustomerIncidentsRelationManager extends RelationManager
{
    protected static string $relationship = 'cleaningCustomerIncidents';

    protected static ?string $title = 'بلاغات التنظيف حول العميل';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['booking', 'reporter']))
            ->columns([
                TextColumn::make('booking.booking_number')
                    ->label('رقم الحجز')
                    ->searchable()
                    ->url(fn ($record): ?string => $record->booking !== null && CleaningBookingResource::canView($record->booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record->booking])
                        : null)
                    ->placeholder('—'),
                TextColumn::make('reporter.name')
                    ->label('المبلّغ')
                    ->description(fn ($record): string => $record->reporter?->phone ?: 'لا يوجد هاتف')
                    ->placeholder('—'),
                TextColumn::make('reporter_role')
                    ->label('صفة المبلّغ')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => CleaningCustomerIncidentResource::roleLabel($state)),
                TextColumn::make('categories')
                    ->label('الفئات')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => CleaningCustomerIncidentResource::categoryLabel($state))
                    ->wrap(),
                TextColumn::make('description')
                    ->label('التفاصيل')
                    ->limit(100)
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label('تاريخ البلاغ')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginationPageOptions([10, 25, 50]);
    }
}
