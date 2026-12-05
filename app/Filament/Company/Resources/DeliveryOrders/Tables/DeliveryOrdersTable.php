<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryOrders\Tables;

use App\Filament\Company\Support\OperationalOrders;
use Filament\Forms\Components\DatePicker;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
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
                    ->label(__('delivery_company.orders.fields.order_number'))
                    ->description(fn (DeliveryOrder $record): ?string => OperationalOrders::merchantReference($record))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('customer_name')
                    ->label(__('delivery_company.orders.fields.customer_name'))
                    ->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source_type')
                    ->label(__('delivery_company.orders.fields.source_type'))
                    ->state(fn (DeliveryOrder $record): string => $record->source_type ?? 'manual')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'restaurant_order' => __('delivery_company.orders.sources.restaurant'),
                        'supermarket_order' => __('delivery_company.orders.sources.supermarket'),
                        default => __('delivery_company.orders.sources.manual'),
                    }),
                TextColumn::make('status')
                    ->label(__('delivery_company.orders.fields.status'))
                    ->badge()
                    ->color(fn (?string $state): string => \App\Filament\Company\Support\OperationalOrders::statusColor($state))
                    ->formatStateUsing(fn (?string $state): string => \App\Filament\Support\AdminDeliveryLabels::orderStatus($state)),
                TextColumn::make('driver.first_name')
                    ->label(__('delivery_company.orders.fields.driver'))
                    ->searchable()->placeholder('—'),
                TextColumn::make('attention_reason')
                    ->label(__('delivery_company.workspace.attention'))
                    ->state(fn (DeliveryOrder $record) => OperationalOrders::reason($record))
                    ->badge()->color('warning')->placeholder('—'),
                TextColumn::make('updated_at')->label(__('delivery_company.workspace.last_update'))->since()->sortable(),
                TextColumn::make('distance_km')
                    ->label(__('delivery_company.orders.fields.distance_km'))
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('delivery_fee')
                    ->label(__('delivery_company.orders.fields.delivery_fee'))
                    ->visible(fn (): bool => auth()->user()?->can('delivery_financial.view') ?? false)
                    ->money(fn (DeliveryOrder $record): string => $record->currency ?? config('delivery.pricing.default_currency', 'SYP')),
                TextColumn::make('created_at')
                    ->label(__('delivery_company.orders.fields.created_at'))
                    ->dateTime('Y-m-d H:i')
                    ->toggleable(isToggledHiddenByDefault: true)->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('delivery_company.orders.fields.status'))
                    ->options($statusOptions),
                SelectFilter::make('source_type')
                    ->label(__('delivery_company.orders.fields.source_type'))
                    ->options([
                        'restaurant_order' => __('delivery_company.orders.sources.restaurant'),
                        'supermarket_order' => __('delivery_company.orders.sources.supermarket'),
                        'manual' => __('delivery_company.orders.sources.manual'),
                    ])->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        return match ($value) {
                            'manual' => $query->where(fn (Builder $manual) => $manual->whereNull('source_type')->orWhereNotIn('source_type', ['restaurant_order', 'supermarket_order'])),
                            'restaurant_order', 'supermarket_order' => $query->where('source_type', $value),
                            default => $query,
                        };
                    }),
                SelectFilter::make('driver_id')->label(__('delivery_company.orders.fields.driver'))
                    ->options(fn (): array => \Modules\Delivery\Models\DeliveryDriver::query()->where('company_id', app(\Modules\Delivery\Services\DeliveryCompanyContextService::class)->companyIdForUser(auth()->user()))->orderBy('first_name')->pluck('first_name', 'id')->all())->searchable(),
                Filter::make('created_at')->schema([
                    DatePicker::make('from')->label(__('delivery_company.workspace.from')),
                    DatePicker::make('until')->label(__('delivery_company.workspace.until')),
                ])->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                    ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('driver'))
            ->recordActions([
                ViewAction::make(),
                \Filament\Actions\ActionGroup::make(\App\Filament\Company\Support\DeliveryOrderActions::make()),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'));
    }
}
