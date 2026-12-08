<?php

declare(strict_types=1);

namespace App\Filament\Resources\Restaurants\Tables;

use App\Enums\RestaurantAdminReadinessFilter;
use Filament\Actions\ViewAction;
use Modules\Resturants\Models\Restaurant;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class RestaurantsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('المطعم')->searchable()->sortable(),
                TextColumn::make('city')->label('المدينة')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('district')->label('الحي')->searchable(),
                TextColumn::make('reputation_score')->label('نقاط الثقة')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('warning_count')->label('التحذيرات')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('visibility_score')->label('درجة الظهور')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('average_rating')->label('متوسط التقييم')->sortable(),
                TextColumn::make('administrative_status')->label('الحالة')->badge()
                    ->state(fn (Restaurant $record): string => match (true) {
                        $record->suspension_until?->isFuture() ?? false => 'موقوف إدارياً',
                        ! $record->is_active => 'غير مفعّل',
                        $record->is_temporarily_closed => 'مغلق مؤقتاً',
                        default => 'مفعّل',
                    })->color(fn (string $state): string => match ($state) {
                        'موقوف إدارياً' => 'danger',
                        'مغلق مؤقتاً' => 'warning',
                        'مفعّل' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('suspension_until')->label('تعليق حتى')->dateTime('Y-m-d H:i')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('readiness')
                    ->label(__('restaurant_admin.filters.readiness_label'))
                    ->options(RestaurantAdminReadinessFilter::options())
                    ->placeholder(__('restaurant_admin.filters.readiness_placeholder'))
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (! is_string($value) || $value === '') {
                            return $query;
                        }

                        $filter = RestaurantAdminReadinessFilter::tryFrom($value);

                        return match ($filter) {
                            RestaurantAdminReadinessFilter::MissingOperatingHours => $query->adminMissingOperatingHours(),
                            RestaurantAdminReadinessFilter::MissingCuisineTypes => $query->adminMissingCuisineTypes(),
                            RestaurantAdminReadinessFilter::MissingAvailableProducts => $query->adminMissingAvailableProducts(),
                            default => $query,
                        };
                    }),
                Filter::make('expiring_documents')->label('وثائق منتهية أو قريبة الانتهاء')
                    ->query(fn (Builder $query): Builder => $query->whereHas('documents', fn (Builder $documents): Builder => $documents->whereNotNull('expires_at')->where('expires_at', '<=', now()->addDays(30)))),
                SelectFilter::make('temp_closure')
                    ->label(__('restaurant_admin.filters.temp_closure_label'))
                    ->options([
                        '1' => __('restaurant_admin.filters.temp_closure_yes'),
                    ])
                    ->placeholder(__('restaurant_admin.filters.temp_closure_placeholder'))
                    ->query(function (Builder $query, array $data): Builder {
                        if (($data['value'] ?? null) !== '1') {
                            return $query;
                        }

                        return $query->where('is_temporarily_closed', true);
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
