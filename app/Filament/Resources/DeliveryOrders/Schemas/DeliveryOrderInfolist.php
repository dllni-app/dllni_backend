<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders\Schemas;

use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use App\Filament\Company\Support\OperationalOrders;
use App\Services\Payments\OperationalCustomerPayment;
use Modules\Delivery\Support\DeliveryPresentation;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\SmOrders\SmOrderResource;
use App\Filament\Support\AdminDeliveryLabels;
use App\Filament\Support\SupportCaseInfolistSection;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;

final class DeliveryOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('ملخص التوصيل')
                ->schema([
                    TextEntry::make('order_number')->label('رقم طلب التوصيل')->copyable(),
                    TextEntry::make('status')
                        ->label('الحالة')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::orderStatus($state)),
                    TextEntry::make('company.name')->label('شركة التوصيل')->placeholder('—')
                        ->url(fn (DeliveryOrder $record): ?string => $record->company && \App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource::canView($record->company)
                            ? \App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource::getUrl('view', ['record' => $record->company]) : null),
                    TextEntry::make('driver.first_name')->label('المندوب')->placeholder('غير معيّن'),
                    TextEntry::make('attention_reason')->label(__('delivery_company.workspace.attention'))->listWithLineBreaks()->color('warning')
                        ->state(fn (DeliveryOrder $record): array => OperationalOrders::reasons($record))->visible(fn (DeliveryOrder $record): bool => OperationalOrders::reasons($record) !== []),
                    TextEntry::make('custody_evidence')->label('الاستلام / العهدة')
                        ->state(fn (DeliveryOrder $record): string => ($record->picked_up_at || data_get($record->source, 'store_handover_confirmed_at') || data_get($record->source, 'picked_up_at'))
                            ? 'يوجد دليل استلام مسجل' : 'لا يوجد دليل استلام مسجل'),
                    TextEntry::make('customer_payment')->label('دفع العميل')->badge()
                        ->state(fn (DeliveryOrder $record): string => OperationalCustomerPayment::delivery($record)['labelAr'])
                        ->url(fn (): ?string => \App\Filament\Pages\PlatformFinancialOperations::canAccess() ? \App\Filament\Pages\PlatformFinancialOperations::getUrl() : null),
                    TextEntry::make('delivery_fee')
                        ->label('رسوم التوصيل')
                        ->money(fn (DeliveryOrder $record): string => $record->currency ?? config('delivery.pricing.default_currency', 'SYP')),
                    TextEntry::make('created_at')->label('تاريخ الإنشاء')->dateTime('Y-m-d H:i'),
                ])
                ->columns(3),

            Section::make('التوقف أو الإلغاء')
                ->schema([
                    TextEntry::make('stop_reason')
                        ->label('سبب التوقف')
                        ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::note($state))
                        ->placeholder('—'),
                    TextEntry::make('stopped_at')->label('وقت التوقف')->dateTime('Y-m-d H:i')->placeholder('—'),
                    TextEntry::make('cancel_reason')->label('سبب الإلغاء')->placeholder('—'),
                    TextEntry::make('cancelled_at')->label('وقت الإلغاء')->dateTime('Y-m-d H:i')->placeholder('—'),
                ])
                ->columns(2)
                ->visible(fn (DeliveryOrder $record): bool => filled($record->stop_reason) || filled($record->cancel_reason)),
            Section::make(__('delivery_admin.operations.milestones'))
                ->schema([
                    \Filament\Infolists\Components\RepeatableEntry::make('recorded_milestones')
                        ->label('')->state(fn (DeliveryOrder $record): array => self::milestones($record))
                        ->schema([
                            TextEntry::make('label')->label('الحدث'),
                            TextEntry::make('at')->label('الوقت')->dateTime('Y-m-d H:i'),
                        ])->columns(2)->columnSpanFull(),
                    TextEntry::make('delivery_failure_code')->label(__('delivery_admin.operations.failure_code'))
                        ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::failureCode($state))
                        ->visible(fn (DeliveryOrder $record): bool => filled($record->delivery_failure_code)),
                    TextEntry::make('delivery_failure_reason')->label(__('delivery_admin.operations.reason'))
                        ->visible(fn (DeliveryOrder $record): bool => filled($record->delivery_failure_reason)),
                ])->columns(2),
            Section::make('الطلب التجاري المرتبط')
                ->schema([
                    TextEntry::make('source_type')
                        ->state(fn (DeliveryOrder $record): string => $record->source !== null ? (string) $record->source_type : 'unknown')
                        ->label('المصدر')
                        ->formatStateUsing(fn (?string $state): string => match ($state) {
                            'restaurant_order' => 'مطعم',
                            'supermarket_order' => 'سوبرماركت',
                            default => __('delivery_company.orders.sources.unknown'),
                        }),
                    TextEntry::make('source_reference')
                        ->label('رقم الطلب الأصلي')
                        ->state(fn (DeliveryOrder $record): string => (string) ($record->source?->order_number ?? '—'))
                        ->url(fn (DeliveryOrder $record): ?string => self::sourceUrl($record)),
                    TextEntry::make('merchant_status')
                        ->label('حالة التاجر')
                        ->formatStateUsing(fn (?string $state, DeliveryOrder $record): string => AdminDeliveryLabels::merchantStatus($state, $record->source_type))
                        ->placeholder('—'),
                    TextEntry::make('estimated_preparation_minutes')->label('وقت التحضير المتوقع')->suffix(' دقيقة')->placeholder('—'),
                    TextEntry::make('estimated_ready_at')->label('الجاهزية المتوقعة')->dateTime('Y-m-d H:i')->placeholder('—'),
                    TextEntry::make('merchant_ready_at')->label('وقت جاهزية التاجر')->dateTime('Y-m-d H:i')->placeholder('—'),
                ])
                ->columns(3)
                ->collapsible(),

            Section::make('العميل')->collapsible()->collapsed()
                ->schema([
                    TextEntry::make('customer_name')->label('الاسم'),
                    TextEntry::make('customer_phone')->label('الهاتف')->copyable()->placeholder('—'),
                    TextEntry::make('customer_notes')->label('ملاحظات العميل')->placeholder('—')->columnSpanFull(),
                ])
                ->columns(2),

            Section::make('الاستلام والتسليم')->collapsible()->collapsed()
                ->schema([
                    TextEntry::make('pickup_address')->label('عنوان الاستلام')->columnSpanFull(),
                    TextEntry::make('dropoff_address')->label('عنوان التسليم')->columnSpanFull(),
                ])
                ->columns(2),

            Section::make('المندوب والتتبع')->collapsible()->collapsed()
                ->schema([
                    TextEntry::make('tracking_freshness')->label('حداثة الموقع')
                        ->state(fn (DeliveryOrder $record): string => $record->driver?->latestLocation?->recorded_at === null
                            ? 'الموقع غير متاح' : ($record->driver->latestLocation->recorded_at->lte(now()->subMinutes(15)) ? 'آخر موقع معروف (قديم)' : 'موقع حديث')),
                    TextEntry::make('driver.company.name')->label('شركة المندوب')->placeholder('—'),
                    TextEntry::make('driver.availability_status')
                        ->label('حالة المندوب')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::driverAvailability($state))
                        ->placeholder('—'),
                    TextEntry::make('driver.last_seen_at')->label('آخر ظهور')->dateTime('Y-m-d H:i')->placeholder('—'),
                    TextEntry::make('driver.latestLocation.latitude')->label('آخر خط عرض')->copyable()->placeholder('—'),
                    TextEntry::make('driver.latestLocation.longitude')->label('آخر خط طول')->copyable()->placeholder('—'),
                    TextEntry::make('driver.latestLocation.recorded_at')->label('وقت آخر موقع')->dateTime('Y-m-d H:i')->placeholder('—'),
                ])
                ->columns(3)
                ->visible(fn (DeliveryOrder $record): bool => DeliveryPresentation::hasActiveDriverAssignment($record)
                    && (int) $record->driver?->company_id === (int) $record->company_id),

            Section::make(__('delivery_admin.operations.dispatch_diagnostics'))
                ->collapsed()
                ->schema([
                    TextEntry::make('pickup_latitude')->label('خط عرض الاستلام')->copyable(),
                    TextEntry::make('pickup_longitude')->label('خط طول الاستلام')->copyable(),
                    TextEntry::make('dropoff_latitude')->label('خط عرض التسليم')->copyable(),
                    TextEntry::make('dropoff_longitude')->label('خط طول التسليم')->copyable(),
                    TextEntry::make('dispatch_phase')->label('مرحلة الإسناد')->formatStateUsing(fn (?string $state): string => AdminDeliveryLabels::dispatchPhase($state))->placeholder('—'),
                    TextEntry::make('dispatch_wave')->label('موجة الإسناد')->placeholder('—'),
                    TextEntry::make('search_radius_km')->label('نطاق البحث')->suffix(' كم')->placeholder('—'),
                ])->columns(3),

            Section::make(__('delivery_admin.operations.disputes'))
                ->schema([
                    TextEntry::make('dispute_count')->label(__('delivery_admin.operations.disputes'))
                        ->state(fn (DeliveryOrder $record): int => $record->disputes()->count()),
                    TextEntry::make('latest_dispute')->label(__('delivery_admin.operations.ticket'))
                        ->state(fn (DeliveryOrder $record): ?string => $record->disputes()->latest('id')->value('ticket_number'))
                        ->url(function (DeliveryOrder $record): ?string {
                            $dispute = $record->disputes()->latest('id')->first();
                            return $dispute && DeliveryDisputeResource::canView($dispute)
                                ? DeliveryDisputeResource::getUrl('view', ['record' => $dispute]) : null;
                        })->placeholder('—'),
                ])->columns(2)
                ->visible(fn (DeliveryOrder $record): bool => DeliveryDisputeResource::canViewAny() && $record->disputes()->exists()),

            Section::make(__('delivery_admin.closure.support_cases'))
                ->schema([
                    TextEntry::make('support_case_count')->label(__('delivery_admin.closure.support_cases'))
                        ->state(fn (DeliveryOrder $record): int => $record->supportCases()->count()),
                    TextEntry::make('latest_support_case')->label(__('delivery_admin.closure.case_reference'))
                        ->state(fn (DeliveryOrder $record): ?string => $record->supportCases()->reorder()->latest('id')->value('case_number'))
                        ->url(function (DeliveryOrder $record): ?string {
                            $case = $record->supportCases()->reorder()->latest('id')->first();
                            return $case && \App\Filament\Resources\SupportCases\SupportCaseResource::canView($case)
                                ? \App\Filament\Resources\SupportCases\SupportCaseResource::getUrl('view', ['record' => $case]) : null;
                        })->placeholder('—'),
                    TextEntry::make('latest_support_description')->label(__('delivery_admin.operations.reason'))
                        ->state(fn (DeliveryOrder $record): ?string => $record->supportCases()->reorder()->latest('id')->value('description'))
                        ->placeholder('—')->columnSpanFull(),
                ])->columns(2)
                ->visible(fn (DeliveryOrder $record): bool => \App\Filament\Resources\SupportCases\SupportCaseResource::canViewAny()
                    && $record->supportCases()->exists()),

        ]);
    }

    private static function milestones(DeliveryOrder $record): array
    {
        $map = [
            'created_at' => 'تم إنشاء طلب التوصيل',
            'merchant_accepted_at' => __('delivery_admin.operations.merchant_accepted'),
            'merchant_ready_at' => __('delivery_admin.operations.merchant_ready'),
            'accepted_at' => __('delivery_admin.operations.driver_accepted'),
            'started_at' => __('delivery_admin.operations.started'),
            'picked_up_at' => __('delivery_admin.operations.picked_up'),
            'delivered_at' => __('delivery_admin.operations.delivered'),
            'completed_at' => __('delivery_admin.operations.completed'),
            'delivery_failed_at' => __('delivery_admin.operations.failed'),
            'returned_to_merchant_at' => __('delivery_admin.operations.returned'),
            'stopped_at' => 'توقف الإسناد',
            'cancelled_at' => 'أُلغي الطلب',
        ];
        $rows = [];
        foreach ($map as $field => $label) {
            if ($record->{$field} !== null) {
                $rows[] = ['label' => $label, 'at' => $record->{$field}];
            }
        }
        if ($record->source_type === 'supermarket_order' && filled(data_get($record->source, 'store_handover_confirmed_at'))) {
            $rows[] = ['label' => __('delivery_admin.operations.handover'), 'at' => \Illuminate\Support\Carbon::parse(data_get($record->source, 'store_handover_confirmed_at'))];
        }
        usort($rows, fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        return $rows;
    }

    private static function sourceUrl(DeliveryOrder $record): ?string
    {
        return match (true) {
            $record->source instanceof Order && OrderResource::canView($record->source) => OrderResource::getUrl('view', ['record' => $record->source]),
            $record->source instanceof SmOrder && SmOrderResource::canView($record->source) => SmOrderResource::getUrl('view', ['record' => $record->source]),
            default => null,
        };
    }
}
