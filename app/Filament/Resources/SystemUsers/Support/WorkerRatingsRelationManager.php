<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningBooking;

final class WorkerRatingsRelationManager extends RelationManager
{
    protected static string $relationship = 'workerCustomerRatings';

    protected static ?string $title = 'تقييمات العمال المتبادلة';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['worker.user', 'booking']))
            ->columns([
                TextColumn::make('worker_name')
                    ->label('العامل')
                    ->state(fn ($record): string => (string) ($record->worker?->user?->name ?: $record->worker?->first_name ?: '—'))
                    ->description(fn ($record): string => (string) ($record->worker?->user?->phone ?: 'لا يوجد هاتف')),
                TextColumn::make('booking_reference')
                    ->label('رقم الحجز')
                    ->state(fn ($record): string => (string) ($record->booking?->booking_number ?? '#'.$record->booking_id))
                    ->url(fn ($record): ?string => $record->booking instanceof CleaningBooking && CleaningBookingResource::canView($record->booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record->booking])
                        : null),
                TextColumn::make('rating_type')
                    ->label('الاتجاه')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => is_object($state) && method_exists($state, 'label') ? (string) $state->label() : (string) ($state ?? '—')),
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
