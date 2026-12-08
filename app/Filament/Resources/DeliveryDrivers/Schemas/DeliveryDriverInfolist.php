<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDrivers\Schemas;

use App\Filament\Company\Support\DriverOperationalStatus;
use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Support\AdminDeliveryLabels;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Modules\Delivery\Models\DeliveryDriver;

final class DeliveryDriverInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('الحالة والثقة')
                ->schema([
                    TextEntry::make('company.name')->label('شركة التوصيل')
                        ->url(fn (DeliveryDriver $record): ?string => $record->company && DeliveryCompanyResource::canView($record->company)
                            ? DeliveryCompanyResource::getUrl('view', ['record' => $record->company], panel: 'admin') : null),
                    TextEntry::make('effective_status')
                        ->label('التوفر الفعلي')->badge()
                        ->state(fn (DeliveryDriver $record): string => DriverOperationalStatus::state($record))
                        ->formatStateUsing(fn (string $state): string => DriverOperationalStatus::label($state))
                        ->color(fn (string $state): string => DriverOperationalStatus::color($state)),
                    TextEntry::make('active_order')
                        ->label('الإسناد الحالي')
                        ->state(fn (DeliveryDriver $record): ?string => DriverOperationalStatus::activeOrder($record)?->order_number)
                        ->url(function (DeliveryDriver $record): ?string {
                            $order = DriverOperationalStatus::activeOrder($record);
                            return $order && DeliveryOrderResource::canView($order) ? DeliveryOrderResource::getUrl('view', ['record' => $order]) : null;
                        })->placeholder('لا يوجد'),
                    TextEntry::make('completion_mode')->label('صلاحية العمل الحالي')
                        ->state(fn (DeliveryDriver $record): ?string => DriverOperationalStatus::completionDescription($record))
                        ->visible(fn (DeliveryDriver $record): bool => DriverOperationalStatus::completionDescription($record) !== null),
                    TextEntry::make('company_restriction')->label('تقييد الشركة')
                        ->state(fn (DeliveryDriver $record): string => ! $record->company?->is_active ? 'الشركة غير نشطة' : ($record->company->platform_dispatch_paused_at !== null ? __('delivery_admin.governance.paused') : ($record->company->is_suspended && $record->company->suspension_reason !== 'financial' ? 'تقييد مستقل' : (\Modules\Delivery\Support\DeliveryWorkEligibility::financiallyRestricted($record->company) ? 'تقييد مالي' : 'لا يوجد')))),
                    TextEntry::make('suspension_reason')->label('سبب الإيقاف')->placeholder('—')->visible(fn (DeliveryDriver $record): bool => filled($record->suspension_reason)),
                    TextEntry::make('suspended_until')->label('الإيقاف حتى')->dateTime('Y-m-d H:i')->placeholder('—')->visible(fn (DeliveryDriver $record): bool => filled($record->suspended_until)),
                    TextEntry::make('trust_score')->label('نقاط الثقة'),
                    TextEntry::make('open_disputes_count')->label('النزاعات المفتوحة'),
                    TextEntry::make('orders_count')->label('إجمالي طلبات التوصيل')->placeholder('0'),
                    TextEntry::make('last_seen_at')->label('آخر ظهور')->dateTime('Y-m-d H:i')->placeholder('—'),
                ])
                ->columns(3),

            Section::make('بيانات المندوب')
                ->schema([
                    TextEntry::make('first_name')->label('الاسم'),
                    TextEntry::make('phone')->label('الهاتف')->copyable()->placeholder('—'),
                    TextEntry::make('user.email')->label('البريد')->placeholder('—'),
                    TextEntry::make('company.name')->label('شركة التوصيل')->placeholder('—')
                        ->url(fn (DeliveryDriver $record): ?string => $record->company && DeliveryCompanyResource::canView($record->company) ? DeliveryCompanyResource::getUrl('view', ['record' => $record->company]) : null),
                    TextEntry::make('vehicle_type')
                        ->label('نوع المركبة')
                        ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::vehicleType($state))
                        ->placeholder('—'),
                    TextEntry::make('plate_number')->label('رقم اللوحة')->placeholder('—'),
                ])
                ->collapsible()->collapsed()->columns(3),

            Section::make('آخر موقع')
                ->collapsible()->collapsed()
                ->schema([
                    TextEntry::make('latestLocation.latitude')->label('خط العرض')->copyable()->placeholder('—'),
                    TextEntry::make('latestLocation.longitude')->label('خط الطول')->copyable()->placeholder('—'),
                    TextEntry::make('latestLocation.recorded_at')->label('وقت التسجيل')->dateTime('Y-m-d H:i')->placeholder('—'),
                ])
                ->columns(3)
                ->visible(fn (DeliveryDriver $record): bool => $record->latestLocation !== null),

        ]);
    }
}
