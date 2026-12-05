<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryDrivers\Tables;

use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use App\Filament\Company\Support\DriverOperationalStatus;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryDriver;

final class DeliveryDriversTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('first_name')
                    ->label(__('delivery_company.drivers.fields.first_name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label(__('delivery_company.drivers.fields.phone'))
                    ->placeholder('—'),
                TextColumn::make('effective_status')
                    ->label(__('delivery_company.workspace.effective_status'))
                    ->state(fn (DeliveryDriver $record): string => DriverOperationalStatus::state($record))
                    ->badge()
                    ->color(fn (string $state): string => DriverOperationalStatus::color($state))
                    ->formatStateUsing(fn (string $state): string => DriverOperationalStatus::label($state))
                    ->description(fn (DeliveryDriver $record): ?string => DriverOperationalStatus::completionDescription($record)),
                TextColumn::make('active_order')
                    ->label(__('delivery_company.drivers.fields.active_order'))
                    ->state(fn (DeliveryDriver $record) => DriverOperationalStatus::activeOrder($record)?->order_number)
                    ->url(fn (DeliveryDriver $record): ?string => DriverOperationalStatus::orderUrl($record))
                    ->visible(fn (): bool => \App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny())
                    ->placeholder('—'),
                IconColumn::make('is_active')
                    ->label(__('delivery_company.drivers.fields.is_active'))
                    ->boolean()->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_suspended')
                    ->label(__('delivery_company.drivers.fields.is_suspended'))
                    ->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('trust_score')
                    ->label(__('delivery_company.drivers.fields.trust_score'))
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_seen_at')
                    ->label(__('delivery_company.drivers.fields.last_seen_at'))
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('effective_status')
                    ->label(__('delivery_company.workspace.effective_status'))
                    ->options(DriverOperationalStatus::options())
                    ->query(function (Builder $query, array $data): Builder {
                        $company = app(\Modules\Delivery\Services\DeliveryCompanyContextService::class)->resolveFromUser(auth()->user());
                        return DriverOperationalStatus::filter($query, (string) ($data['value'] ?? ''), \Modules\Delivery\Support\DeliveryWorkEligibility::mayReceiveWork($company));
                    }),
                SelectFilter::make('availability_status')
                    ->label(__('delivery_company.drivers.fields.availability_status'))
                    ->options(collect(['available', 'busy', 'offline'])->mapWithKeys(fn ($state) => [$state => DriverOperationalStatus::label($state)])->all())
                    ->hidden(),
                TernaryFilter::make('is_active')->label(__('delivery_company.drivers.fields.is_active')),
                TernaryFilter::make('is_suspended')->label(__('delivery_company.drivers.fields.is_suspended')),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->recordActions([
                ViewAction::make(),
                \Filament\Actions\ActionGroup::make(\App\Filament\Company\Support\DeliveryDriverActions::make()),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('first_name')->orderBy('id'));
    }
}
