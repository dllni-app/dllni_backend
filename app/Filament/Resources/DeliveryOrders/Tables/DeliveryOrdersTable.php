<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\Tables;

use App\Filament\Support\AdminDeliveryLabels;
use App\Filament\Company\Support\OperationalOrders;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use Filament\Actions\ViewAction;
use App\Filament\Support\DeliveryOrderSearch;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryOrder;

final class DeliveryOrdersTable
{
    public static function configure(Table $table): Table
    {
        $statusOptions = collect(DeliveryOrderStatus::cases())
            ->mapWithKeys(fn (DeliveryOrderStatus $status): array => [
                $status->value => __('delivery_company.orders.enums.status.'.$status->value),
            ])
            ->all();

        return $table
            ->columns([
                TextColumn::make('order_number')
                    ->label('رقم الطلب')
                    ->description(fn (DeliveryOrder $record): string => match ($record->source_type) {
                        'restaurant_order' => 'مطعم',
                        'supermarket_order' => 'سوبرماركت',
                        default => __('delivery_company.orders.sources.unknown'),
                    }.(OperationalOrders::merchantReference($record) ? ' · '.OperationalOrders::merchantReference($record) : ''))
                    ->copyable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => DeliveryOrderSearch::reference($query, $search))
                    ->sortable(),
                TextColumn::make('source_type')
                    ->label('المصدر')
                    ->state(fn (DeliveryOrder $record): string => $record->source_type ?: 'unknown')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'restaurant_order' => 'مطعم',
                        'supermarket_order' => 'سوبرماركت',
                        default => __('delivery_company.orders.sources.unknown'),
                    })->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('merchant_name')
                    ->label(__('delivery_admin.operations.merchant'))
                    ->state(fn (DeliveryOrder $record): ?string => DeliveryOrderSearch::merchantName($record))
                    ->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('company.name')
                    ->label('شركة التوصيل')
                    ->searchable()
                    ->placeholder('—'),
                TextColumn::make('driver.first_name')
                    ->label('المندوب')
                    ->searchable()
                    ->placeholder('غير معيّن')
                    ->description(fn (DeliveryOrder $record): ?string => $record->driver_id !== null
                        && ! in_array($record->status, DeliveryOrder::activeAssignmentStatuses(), true) ? 'إسناد سابق' : null),
                TextColumn::make('customer_name')
                    ->label('العميل')
                    ->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->description(fn (DeliveryOrder $record): ?string => OperationalOrders::reason($record))
                    ->color(fn (?string $state): string => OperationalOrders::statusColor($state))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state
                        ? __('delivery_company.orders.enums.status.'.$state)
                        : '—'),
                TextColumn::make('attention_reason')
                    ->label(__('delivery_company.workspace.attention'))
                    ->state(fn (DeliveryOrder $record): ?string => OperationalOrders::reason($record))
                    ->badge()->color('warning')->placeholder('—')->toggleable(),
                TextColumn::make('dispatch_phase')
                    ->label('مرحلة الإسناد')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::dispatchPhase($state))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('distance_km')
                    ->label('المسافة')
                    ->suffix(' كم')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('delivery_fee')
                    ->label('رسوم التوصيل')
                    ->money(fn (DeliveryOrder $record): string => $record->currency ?? config('delivery.pricing.default_currency', 'SYP'))
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->since()->dateTimeTooltip('Y-m-d H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('operation')->label('نطاق العمليات')->options([
                    'active' => 'طلبات نشطة', 'attention' => 'تحتاج انتباه', 'assigned' => 'الإسنادات النشطة',
                    'custody' => __('delivery_admin.closure.outstanding_custody'),
                    'completed_today' => 'اكتملت اليوم', 'history' => 'السجل',
                    ...OperationalOrders::attentionOptions(),
                ])->query(fn (Builder $query, array $data): Builder => OperationalOrders::query($query, $data['value'] ?? 'all')),
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options($statusOptions),
                SelectFilter::make('company_id')
                    ->label('شركة التوصيل')
                    ->relationship('company', 'name')
                    ->searchable(),
                SelectFilter::make('source_type')
                    ->label('المصدر')
                    ->options([
                        'restaurant_order' => 'مطعم',
                        'supermarket_order' => 'سوبرماركت',
                    ])->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'restaurant_order', 'supermarket_order' => $query->where('source_type', $data['value']),
                        default => $query,
                    }),
                Filter::make('merchant_name')->label(__('delivery_admin.operations.merchant'))
                    ->schema([TextInput::make('name')->label(__('delivery_admin.operations.merchant'))->maxLength(100)])
                    ->query(fn (Builder $query, array $data): Builder => DeliveryOrderSearch::merchant($query, (string) ($data['name'] ?? ''))),
                Filter::make('created_period')->label(__('delivery_admin.operations.created_period'))
                    ->schema([
                        DatePicker::make('from')->label(__('delivery_admin.operations.from')),
                        DatePicker::make('through')->label(__('delivery_admin.operations.through')),
                    ])->query(fn (Builder $query, array $data): Builder => DeliveryOrderSearch::createdPeriod($query, $data)),
                Filter::make('refund_review')->label(__('delivery_admin.operations.refund_review'))
                    ->query(fn (Builder $query): Builder => DeliveryOrderSearch::refundReview($query)),
                TernaryFilter::make('driver_id')
                    ->label('حالة تعيين المندوب')
                    ->placeholder('الكل')
                    ->trueLabel(__('delivery_admin.operations.assigned'))
                    ->falseLabel(__('delivery_admin.operations.no_active_assignment'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->activeAssignment(),
                        false: fn (Builder $query): Builder => $query->whereNotIn('delivery_orders.id', DeliveryOrder::query()->activeAssignment()->select('delivery_orders.id')),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => OperationalOrders::withAttentionReason($query, null))
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

}
