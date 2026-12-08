<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDrivers\Tables;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Company\Support\DriverOperationalStatus;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class DeliveryDriversTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('first_name')
                    ->label('المندوب')
                    ->searchable(['first_name', 'phone'])
                    ->sortable(),
                TextColumn::make('company.name')
                    ->label('الشركة')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label('الهاتف')
                    ->searchable()
                    ->copyable()
                    ->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('effective_status')
                    ->label('التوفر الفعلي')->badge()
                    ->state(fn ($record) => DriverOperationalStatus::state($record))
                    ->formatStateUsing(fn (string $state): string => DriverOperationalStatus::label($state))
                    ->color(fn (string $state): string => DriverOperationalStatus::color($state))
                    ->description(fn ($record): ?string => DriverOperationalStatus::completionDescription($record)),
                TextColumn::make('active_order')->label('الطلب الحالي')
                    ->state(fn ($record): ?string => DriverOperationalStatus::activeOrder($record)?->order_number)
                    ->placeholder('لا يوجد')
                    ->url(function ($record): ?string {
                        $order = DriverOperationalStatus::activeOrder($record);
                        return $order && \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canView($order)
                            ? \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('view', ['record' => $order], panel: 'admin') : null;
                    }),
                AdminBooleanStatus::column('has_active_assignment')->label('إسناد نشط')->toggleable(isToggledHiddenByDefault: true),
                AdminBooleanStatus::column('is_active')
                    ->label('نشط')->toggleable(isToggledHiddenByDefault: true),
                AdminBooleanStatus::column('is_suspended')
                    ->label('موقوف')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('trust_score')
                    ->label('الثقة')
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('open_disputes_count')
                    ->label('نزاعات مفتوحة')
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_seen_at')
                    ->label('آخر ظهور')
                    ->dateTime('Y-m-d H:i')
                    ->since()
                    ->dateTimeTooltip('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('created_at')->dateTime('Y-m-d H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('company_id')
                    ->label('شركة التوصيل')
                    ->relationship('company', 'name')
                    ->searchable(),
                TernaryFilter::make('effective_available')->label('متاح فعلياً')
                    ->trueLabel('متاح للعمل')->falseLabel('غير متاح للعمل')
                    ->queries(
                        true: fn (Builder $query): Builder => \Modules\Delivery\Support\DeliveryWorkEligibility::availableAcrossCompanies($query),
                        false: fn (Builder $query): Builder => $query->whereNotIn('delivery_drivers.id', \Modules\Delivery\Support\DeliveryWorkEligibility::availableAcrossCompanies(\Modules\Delivery\Models\DeliveryDriver::query())->select('delivery_drivers.id')),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                SelectFilter::make('effective_status')
                    ->label('التوفر الفعلي')->options(DriverOperationalStatus::options())
                    ->query(fn (Builder $query, array $data): Builder => \Modules\Delivery\Support\DeliveryWorkEligibility::driverStatusQuery($query, $data['value'] ?? '', null)),
                TernaryFilter::make('is_active')->label('نشط'),
                TernaryFilter::make('is_suspended')->label('موقوف'),
                TernaryFilter::make('stale')
                    ->label('آخر ظهور قديم')
                    ->placeholder('الكل')
                    ->trueLabel('أقدم من 15 دقيقة')
                    ->falseLabel('خلال 15 دقيقة')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where(function (Builder $inner): void {
                            $inner->whereNull('last_seen_at')
                                ->orWhere('last_seen_at', '<=', now()->subMinutes(15));
                        }),
                        false: fn (Builder $query): Builder => $query->where('last_seen_at', '>', now()->subMinutes(15)),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'company',
                'latestLocation',
            ]))
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultSort('last_seen_at', 'desc');
    }
}
