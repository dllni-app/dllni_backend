<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies\Tables;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Support\AdminDeliveryAccess;
use Modules\Delivery\Models\DeliveryCompany;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Support\DeliveryWorkEligibility;

final class DeliveryCompaniesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('delivery_admin.companies.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('owner.name')
                    ->label(__('delivery_admin.companies.fields.owner'))
                    ->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('account_balances')
                    ->label(__('delivery_company.financial.fields.current_balance'))
                    ->visible(fn (): bool => AdminDeliveryAccess::allows('platform_finance.view'))
                    ->state(fn (DeliveryCompany $record): array => $record->financialAccounts->map(fn ($account): string => $account->current_balance.' '.$account->currency)->all())
                    ->listWithLineBreaks()->placeholder('لم يتم تهيئة حساب مالي')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('drivers_count')->label('المندوبون')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('available_drivers_count')->label('متاحون')->sortable()
                    ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource::canViewAny()
                        ? \App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource::getUrl('index', ['filters' => ['company_id' => ['value' => $record->id], 'effective_available' => ['value' => '1']]], panel: 'admin') : null),
                TextColumn::make('restricted_drivers_count')->label('مقيدون')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stopped_orders_count')->label('طلبات متوقفة')->sortable()
                    ->url(fn (DeliveryCompany $record): ?string => self::orderListUrl($record, ['status' => ['value' => 'stopped']])),
                TextColumn::make('effective_status')->label('الأهلية التشغيلية')->badge()
                    ->state(fn (DeliveryCompany $record): string => ! $record->is_active ? 'غير نشطة' : ($record->is_suspended && $record->suspension_reason !== 'financial' ? 'تقييد مستقل' : ($record->platform_dispatch_paused_at !== null ? __('delivery_admin.governance.paused') : ($record->financially_restricted || $record->is_suspended ? 'تقييد مالي' : 'مؤهلة')))),
                TextColumn::make('active_orders_count')->label('الإسنادات النشطة')->sortable()
                    ->url(fn (DeliveryCompany $record): ?string => self::orderListUrl($record, ['operation' => ['value' => 'assigned']])),
                AdminBooleanStatus::column('is_active')->label('نشطة')->toggleable(isToggledHiddenByDefault: true),
                AdminBooleanStatus::column('is_suspended')
                    ->label(__('delivery_company.financial.fields.is_suspended'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')
                    ->label(__('delivery_admin.companies.fields.phone'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime('Y-m-d H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                \Filament\Tables\Filters\SelectFilter::make('company_id')->attribute('id')->label('شركة التوصيل')
                    ->options(fn (): array => DeliveryCompany::query()->orderBy('name')->limit(100)->pluck('name', 'id')->all())
                    ->searchable(),
                TernaryFilter::make('eligible')->label('الأهلية التشغيلية')->trueLabel('مؤهلة')->falseLabel('غير مؤهلة')
                    ->queries(
                        true: fn (Builder $query): Builder => DeliveryWorkEligibility::companyAcceptsWorkQuery($query),
                        false: fn (Builder $query): Builder => $query->whereNotIn('delivery_companies.id', DeliveryWorkEligibility::companyAcceptsWorkQuery(DeliveryCompany::query())->select('delivery_companies.id')),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->defaultSort('name');
    }

    private static function orderListUrl(DeliveryCompany $record, array $filters): ?string
    {
        return \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny()
            ? \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('index', ['filters' => ['company_id' => ['value' => $record->id], ...$filters]], panel: 'admin')
            : null;
    }
}
