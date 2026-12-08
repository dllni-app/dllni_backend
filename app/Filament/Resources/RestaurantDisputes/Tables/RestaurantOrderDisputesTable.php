<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantDisputes\Tables;

use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Resturants\Enums\RestaurantDisputeStatus;

final class RestaurantOrderDisputesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('ticket_number')->label('رقم التذكرة')->searchable()->sortable(),
                TextColumn::make('order.order_number')->label('رقم الطلب')->searchable(),
                TextColumn::make('order.restaurant.name')->label('المطعم')->searchable(),
                TextColumn::make('description')->label('الشكوى')->limit(70)->searchable()->placeholder('—'),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(function ($state): string {
                        $value = $state instanceof RestaurantDisputeStatus ? $state->value : $state;

                        return __('restaurant_admin.enums.dispute_status.'.($value ?? 'open'));
                    }),
                TextColumn::make('resolution_type')
                    ->label('القرار')
                    ->toggleable(isToggledHiddenByDefault: true)->badge()
                    ->placeholder('-')
                    ->formatStateUsing(function ($state): string {
                        $value = $state instanceof BackedEnum ? $state->value : $state;

                        return $value ? __('restaurant_admin.enums.resolution_type.'.$value) : '-';
                    }),
                TextColumn::make('payout_hold_status')
                    ->label('حالة التجميد المسجلة')
                    ->toggleable(isToggledHiddenByDefault: true)->badge()
                    ->formatStateUsing(function ($state): string {
                        $value = $state instanceof BackedEnum ? $state->value : $state;

                        return __('restaurant_admin.enums.payout_hold_status.'.($value ?? 'held'));
                    }),
                TextColumn::make('created_at')->label('تاريخ الإنشاء')->since()->sortable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ])->defaultSort('created_at', 'asc');
    }
}
