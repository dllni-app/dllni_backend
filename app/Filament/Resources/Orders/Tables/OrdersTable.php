<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Tables;

use Filament\Actions\ViewAction;
use App\Filament\Support\RestaurantOrderAttention;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Enums\OrderType;
use Modules\Resturants\Models\Order;

final class OrdersTable
{
    public static function configure(Table $table): Table
    {
        $statusOptions = collect(OrderStatus::cases())
            ->mapWithKeys(fn (OrderStatus $case): array => [
                $case->value => __('restaurant_admin.enums.order_status.'.$case->value),
            ])
            ->all();

        return $table
            ->searchPlaceholder('ابحث برقم الطلب، اسم العميل، هاتف العميل أو المطعم')
            ->columns([
                TextColumn::make('order_number')->label('رقم الطلب')->searchable()->sortable(),
                TextColumn::make('restaurant.name')->label('المطعم')->searchable()->sortable(),
                TextColumn::make('user.name')->label('العميل')->searchable(),
                TextColumn::make('user.phone')->label('هاتف العميل')->searchable()->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(function ($state): string {
                        $value = $state?->value ?? $state;

                        return $value ? __('restaurant_admin.enums.order_status.'.$value) : '—';
                    }),
                TextColumn::make('order_type')
                    ->label('نوع التنفيذ')
                    ->badge()
                    ->formatStateUsing(function ($state): string {
                        $value = $state instanceof OrderType ? $state->value : $state;

                        return match ($value) {
                            'delivery' => 'توصيل',
                            'pickup' => 'استلام',
                            'dine_in' => 'داخل المطعم',
                            default => $value ?? '—',
                        };
                    })->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deliveryOrder.status')
                    ->label('حالة التوصيل')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => $state
                        ? __('delivery_company.orders.enums.status.'.$state)
                        : '—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('attention')
                    ->label('تحتاج متابعة')
                    ->state(fn (Order $record): ?string => RestaurantOrderAttention::label($record))
                    ->badge()
                    ->color('danger')->placeholder('—'),
                TextColumn::make('estimated_ready_at')
                    ->label('الجاهزية المتوقعة')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_amount')->label('المجموع')->money(config('app.currency', 'SYP')),
                TextColumn::make('created_at')->label('التاريخ')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'restaurant',
                'user',
                'deliveryOrder',
                'disputes',
            ]))
            ->filters([
                SelectFilter::make('status')->label('الحالة')->options($statusOptions),
                SelectFilter::make('restaurant_id')
                    ->label('المطعم')
                    ->relationship('restaurant', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('order_type')
                    ->label('نوع التنفيذ')
                    ->options([
                        OrderType::Delivery->value => 'توصيل',
                        OrderType::Pickup->value => 'استلام',
                        OrderType::DineIn->value => 'داخل المطعم',
                    ]),
                Filter::make('created_today')
                    ->label('طلبات اليوم')
                    ->query(fn (Builder $query): Builder => $query->whereDate('created_at', today())),
                Filter::make('late_preparation')
                    ->label('تحضير متأخر')
                    ->query(fn (Builder $query): Builder => RestaurantOrderAttention::latePreparation($query)),
                Filter::make('ready_waiting_pickup')
                    ->label('جاهز وينتظر الاستلام')
                    ->query(fn (Builder $query): Builder => $query
                        ->where('status', OrderStatus::ReadyForPickup->value)
                        ->whereNotNull('ready_for_pickup_at')),
                Filter::make('has_dispute')
                    ->label('نزاع مفتوح')
                    ->query(fn (Builder $query): Builder => $query->whereHas('disputes', fn (Builder $disputes): Builder => RestaurantOrderAttention::openDisputes($disputes))),
                Filter::make('has_delivery_issue')
                    ->label('مشكلة توصيل')
                    ->query(fn (Builder $query): Builder => RestaurantOrderAttention::deliveryIssue($query)),
                Filter::make('created_at')
                    ->label('نطاق التاريخ')
                    ->form([
                        DatePicker::make('from')->label('من')->native(false),
                        DatePicker::make('to')->label('إلى')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('created_at', '>=', $date))
                        ->when($data['to'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('created_at', '<=', $date))),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

}
