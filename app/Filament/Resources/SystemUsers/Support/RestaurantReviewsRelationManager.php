<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class RestaurantReviewsRelationManager extends RelationManager
{
    protected static string $relationship = 'reviews';

    protected static ?string $title = 'تقييمات المطاعم';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('restaurant:id,name'))
            ->columns([
                TextColumn::make('restaurant.name')
                    ->label('المطعم')
                    ->placeholder('—'),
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
