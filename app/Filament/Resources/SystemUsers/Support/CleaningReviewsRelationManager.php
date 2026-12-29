<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\EventBookings\EventBookingResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\EventBooking;

final class CleaningReviewsRelationManager extends RelationManager
{
    protected static string $relationship = 'bookingReviews';

    protected static ?string $title = 'تقييمات الحجوزات';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('booking'))
            ->columns([
                TextColumn::make('booking_reference')
                    ->label('رقم الحجز')
                    ->state(fn ($record): string => (string) ($record->booking?->booking_number ?? '#'.$record->booking_id))
                    ->url(fn ($record): ?string => match (true) {
                        $record->booking instanceof CleaningBooking && CleaningBookingResource::canView($record->booking) => CleaningBookingResource::getUrl('view', ['record' => $record->booking]),
                        $record->booking instanceof EventBooking && EventBookingResource::canView($record->booking) => EventBookingResource::getUrl('view', ['record' => $record->booking]),
                        default => null,
                    }),
                TextColumn::make('rating')
                    ->label('التقييم')
                    ->badge(),
                TextColumn::make('comment')
                    ->label('التعليق')
                    ->limit(100)
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('التاريخ')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginationPageOptions([10, 25, 50]);
    }
}
