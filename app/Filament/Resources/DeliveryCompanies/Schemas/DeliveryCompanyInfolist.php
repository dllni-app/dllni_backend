<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies\Schemas;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Support\AdminDeliveryAccess;
use Filament\Infolists\Components\RepeatableEntry;
use Modules\Delivery\Models\DeliveryCompany;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class DeliveryCompanyInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('الحالة التشغيلية')
                ->columns(3)
                ->schema([
                    TextEntry::make('drivers_count')->label('المندوبون')
                        ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource::canViewAny() ? \App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource::getUrl('index', ['filters' => ['company_id' => ['value' => $record->id]]]) : null),
                    TextEntry::make('available_drivers_count')->label('متاحون')
                        ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource::canViewAny()
                            ? \App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource::getUrl('index', ['filters' => ['company_id' => ['value' => $record->id], 'effective_available' => ['value' => '1']]], panel: 'admin') : null),
                    TextEntry::make('restricted_drivers_count')->label('مقيدون'),
                    TextEntry::make('staff_count')->label('موظفو الشركة'),
                    TextEntry::make('stopped_orders_count')->label('طلبات متوقفة')
                        ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny() ? \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('index', ['filters' => ['company_id' => ['value' => $record->id], 'status' => ['value' => 'stopped']]]) : null),
                    TextEntry::make('effective_status')->label('الأهلية التشغيلية')->badge()
                        ->state(fn (DeliveryCompany $record): string => ! $record->is_active ? 'غير نشطة' : ($record->is_suspended && $record->suspension_reason !== 'financial' ? 'تقييد مستقل' : ($record->platform_dispatch_paused_at !== null ? __('delivery_admin.governance.paused') : (\Modules\Delivery\Support\DeliveryWorkEligibility::financiallyRestricted($record) || $record->is_suspended ? 'تقييد مالي' : 'مؤهلة')))),
                    TextEntry::make('active_orders_count')->label('الإسنادات النشطة')
                        ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny()
                            ? \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('index', ['filters' => ['company_id' => ['value' => $record->id], 'operation' => ['value' => 'assigned']]]) : null),
                    TextEntry::make('custody_orders_count')->label(__('delivery_admin.closure.outstanding_custody'))
                        ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::canViewAny()
                            ? \App\Filament\Resources\DeliveryOrders\DeliveryOrderResource::getUrl('index', ['filters' => [
                                'company_id' => ['value' => $record->id], 'operation' => ['value' => 'custody']]]) : null),
                    TextEntry::make('suspension_reason')->label('سبب التقييد')->placeholder('—')->visible(fn (DeliveryCompany $record): bool => filled($record->suspension_reason)),
                    TextEntry::make('platform_dispatch_paused_at')->label(__('delivery_admin.governance.paused_at'))->dateTime()->placeholder('—')->visible(fn (DeliveryCompany $record): bool => filled($record->platform_dispatch_paused_at)),
                    TextEntry::make('platform_dispatch_pause_reason')->label(__('delivery_admin.governance.reason'))->placeholder('—')->columnSpanFull()->visible(fn (DeliveryCompany $record): bool => filled($record->platform_dispatch_pause_reason)),
                    TextEntry::make('suspended_until')->label('انتهاء التقييد')->dateTime()->placeholder('—')->visible(fn (DeliveryCompany $record): bool => filled($record->suspended_until)),
                ]),
            Section::make(__('delivery_admin.companies.sections.profile'))
                ->collapsible()->collapsed()->columns(2)
                ->schema([
                    TextEntry::make('name')->label(__('delivery_admin.companies.fields.name')),
                    TextEntry::make('legal_name')->label(__('delivery_admin.companies.fields.legal_name')),
                    TextEntry::make('owner.name')->label(__('delivery_admin.companies.fields.owner')),
                    TextEntry::make('phone')->label(__('delivery_admin.companies.fields.phone')),
                    TextEntry::make('email')->label(__('delivery_admin.companies.fields.email')),
                    TextEntry::make('address')->label(__('delivery_admin.companies.fields.address')),
                ]),
            Section::make(__('delivery_company.financial.sections.summary'))
                ->collapsible()->collapsed()
                ->visible(fn (): bool => AdminDeliveryAccess::allows('platform_finance.view'))
                ->columns(2)
                ->schema([
                    TextEntry::make('account_status')->label('الحسابات المالية')
                        ->state(fn (DeliveryCompany $record): string => $record->financialAccounts->isEmpty() ? 'لم يتم تهيئة حساب مالي' : 'الحسابات المسجلة')
                        ->url(fn (DeliveryCompany $record): ?string => \App\Filament\Pages\PlatformFinancialOperations::canAccess()
                            ? \App\Filament\Pages\PlatformFinancialOperations::getUrl(['focus' => 'delivery', 'company' => (string) $record->id, 'owner' => 'company']) : null),
                    RepeatableEntry::make('financialAccounts')->label('')->schema([
                        TextEntry::make('currency')->label(__('delivery_company.financial.fields.currency')),
                        TextEntry::make('current_balance')->label(__('delivery_company.financial.fields.current_balance')),
                        TextEntry::make('financial_limit')->label(__('delivery_company.financial.fields.financial_limit')),
                        AdminBooleanStatus::entry('is_suspended')->label(__('delivery_company.financial.fields.is_suspended')),
                    ])->columns(4)->columnSpanFull(),
                    AdminBooleanStatus::entry('is_suspended')
                        ->label(__('delivery_company.financial.fields.is_suspended')),
                    TextEntry::make('suspension_reason')
                        ->label(__('delivery_company.financial.fields.suspension_reason'))
                        ->placeholder('—'),
                ]),
        ]);
    }
}
