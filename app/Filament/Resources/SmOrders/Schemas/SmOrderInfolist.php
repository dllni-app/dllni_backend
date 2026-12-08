<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmOrders\Schemas;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Resources\SmOrderDisputes\SmOrderDisputeResource;
use App\Filament\Support\ArabicDashboardLabels;
use App\Filament\Support\SupportCaseInfolistSection;
use App\Services\Payments\OperationalCustomerPayment;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmOrderItem;

final class SmOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('ملخص الطلب')->schema([
                TextEntry::make('order_number')->label('رقم الطلب')->copyable(),
                TextEntry::make('store.name')->label('المتجر')->placeholder('—'),
                TextEntry::make('customer.name')->label('العميل')->placeholder('—'),
                TextEntry::make('status')->label('الحالة')->badge()
                    ->formatStateUsing(fn ($state) => __('supermarket_admin.enums.order_status.'.($state?->value ?? $state))),
                TextEntry::make('customer_payment')->label('حالة الدفع')->badge()
                    ->state(fn (SmOrder $record): string => OperationalCustomerPayment::merchant($record)['labelAr']),
                TextEntry::make('fulfillment_type')->label('نوع التنفيذ')
                    ->state(fn (SmOrder $record): string => $record->deliveryOrder !== null ? 'توصيل' : 'استلام من المتجر'),
                TextEntry::make('created_at')->label('تاريخ الطلب')->dateTime(),
                TextEntry::make('pickup_scheduled_for')->label('الموعد المجدول')->dateTime()->visible(fn (SmOrder $record): bool => $record->pickup_scheduled_for !== null),
                TextEntry::make('estimated_ready_at')->label('الجاهزية المتوقعة')->dateTime()->visible(fn (SmOrder $record): bool => $record->estimated_ready_at !== null),
                TextEntry::make('special_instructions')->label('تعليمات خاصة')->columnSpanFull()->visible(fn (SmOrder $record): bool => filled($record->special_instructions)),
            ])->columns(3),
            Section::make('عناصر الطلب')->schema([
                RepeatableEntry::make('items')->label('')->schema([
                    TextEntry::make('product_display')->label('المنتج')->state(fn (SmOrderItem $record): string => $record->product_name ?: $record->product?->name ?: '—'),
                    TextEntry::make('quantity')->label('الكمية'),
                    self::money('unit_price', 'سعر الوحدة'),
                    self::money('total_price', 'الإجمالي'),
                    TextEntry::make('note')->label('ملاحظات')->visible(fn (SmOrderItem $record): bool => filled($record->note))->columnSpanFull(),
                ])->columns(4),
            ]),
            Section::make('ملخص المبلغ')->schema([
                self::money('subtotal', 'قيمة المنتجات'),
                self::money('promotion_discount_amount', 'خصم العروض')->visible(fn (SmOrder $record): bool => (float) $record->promotion_discount_amount > 0),
                self::money('discount_amount', 'خصم الكوبون'),
                self::money('service_fee', 'رسوم الخدمة'),
                self::money('delivery_fee', 'رسوم التوصيل')->state(fn (SmOrder $record) => $record->delivery_fee ?? $record->deliveryOrder?->delivery_fee),
                self::money('total_amount', 'إجمالي الطلب')->weight('bold'),
            ])->columns(3),
            Section::make('العميل والعنوان')->schema([
                TextEntry::make('customer.phone')->label('هاتف العميل')->copyable()->placeholder('—'),
                TextEntry::make('customer.email')->label('البريد الإلكتروني')->placeholder('—'),
                TextEntry::make('deliveryOrder.dropoff_address')->label('عنوان التسليم')->placeholder('استلام من المتجر')->columnSpanFull(),
            ])->columns(2)->collapsible()->collapsed(),
            Section::make('التوصيل')->schema([
                TextEntry::make('deliveryOrder.order_number')->label('طلب التوصيل')->placeholder('—')
                    ->url(fn (SmOrder $record): ?string => $record->deliveryOrder && DeliveryOrderResource::canView($record->deliveryOrder)
                        ? DeliveryOrderResource::getUrl('view', ['record' => $record->deliveryOrder]) : null),
                TextEntry::make('deliveryOrder.status')->label('حالة التوصيل')->badge()
                    ->formatStateUsing(fn ($state) => __('delivery_company.orders.enums.status.'.($state instanceof \BackedEnum ? $state->value : $state))),
                TextEntry::make('deliveryOrder.company.name')->label('شركة التوصيل')->placeholder('—'),
                TextEntry::make('deliveryOrder.driver.first_name')->label('المندوب')->placeholder('غير معيّن'),
                TextEntry::make('deliveryOrder.stop_reason')->label('سبب التوقف')->placeholder('—')->columnSpanFull(),
            ])->columns(2)->visible(fn (SmOrder $record): bool => $record->deliveryOrder !== null)->collapsible()->collapsed(),
            Section::make('التفاصيل المالية')->description('القيم المحفوظة وقت الطلب؛ لا يعاد احتساب الطلب بقواعد اليوم.')->schema([
                self::money('merchant_gross_amount', 'قيمة المتجر قبل العمولة'),
                self::money('commission_amount', 'عمولة المنصة'),
                self::money('merchant_net_amount', 'صافي مستحق المتجر'),
                self::money('coupon_platform_funded_amount', 'تحمل المنصة من الكوبون'),
                self::money('coupon_merchant_funded_amount', 'تحمل المتجر من الكوبون'),
                self::money('platform_gross_revenue', 'إيراد المنصة قبل دعم الكوبون'),
                self::money('platform_coupon_cost', 'تكلفة الكوبون على المنصة'),
                self::money('platform_net_revenue', 'صافي إيراد المنصة'),
                TextEntry::make('commission_rule_display')->label('قاعدة العمولة')->state(fn (SmOrder $record): string => $record->commission_rule_id === null
                    ? ($record->commission_snapshot === null ? 'طلب تاريخي بدون بيانات عمولة' : 'لا توجد قاعدة فعالة')
                    : '#'.$record->commission_rule_id),
                TextEntry::make('coupon_code_display')->label('الكوبون')->state(fn (SmOrder $record): string => $record->platform_coupon_code ?: $record->platformCoupon?->code ?: $record->coupon?->code ?: '—'),
                TextEntry::make('financial_reversed_at')->label('عكس التسوية')->dateTime()->placeholder('غير معكوس'),
            ])->columns(3)->collapsible()->collapsed(),
            Section::make('سجل الطلب')->schema([
                RepeatableEntry::make('statusLogs')->label('')->schema([
                    TextEntry::make('to_status')->label('الحالة')->formatStateUsing(fn ($state) => __('supermarket_admin.enums.order_status.'.($state instanceof \BackedEnum ? $state->value : $state))),
                    TextEntry::make('changedByUser.name')->label('تم التغيير بواسطة')->placeholder('النظام'),
                    TextEntry::make('created_at')->label('الوقت')->dateTime(),
                    TextEntry::make('notes')->label('ملاحظة')->placeholder('—')->columnSpanFull(),
                ])->columns(3),
                TextEntry::make('accepted_at')->label('وقت القبول')->dateTime()->visible(fn (SmOrder $record): bool => $record->accepted_at !== null),
                TextEntry::make('ready_for_pickup_at')->label('جاهز منذ')->dateTime()->visible(fn (SmOrder $record): bool => $record->ready_for_pickup_at !== null),
                TextEntry::make('picked_up_at')->label('تم الاستلام')->dateTime()->visible(fn (SmOrder $record): bool => $record->picked_up_at !== null),
                TextEntry::make('customer_pickup_confirmed_at')->label('تأكيد العميل')->dateTime()->visible(fn (SmOrder $record): bool => $record->customer_pickup_confirmed_at !== null),
            ])->columns(2)->collapsible()->collapsed(),
            Section::make('الإلغاء')->schema([
                TextEntry::make('cancelled_at')->label('وقت الإلغاء')->dateTime(),
                TextEntry::make('cancellation_reason')->label('سبب الإلغاء')->placeholder('—'),
                TextEntry::make('cancellationPolicy.name')->label('السياسة')->placeholder('—'),
                self::money('cancellation_fee_amount', 'رسوم الإلغاء'),
            ])->columns(2)->visible(fn (SmOrder $record): bool => $record->cancelled_at !== null)->collapsible(),
            Section::make('النزاعات')->schema([
                RepeatableEntry::make('disputes')->label('')->schema([
                    TextEntry::make('ticket_number')->label('رقم النزاع')
                        ->url(fn ($record): ?string => SmOrderDisputeResource::canView($record) ? SmOrderDisputeResource::getUrl('view', ['record' => $record]) : null),
                    TextEntry::make('status')->label('الحالة')->badge()->formatStateUsing(fn ($state) => __('supermarket_admin.enums.dispute_status.'.$state->value)),
                    TextEntry::make('reason')->label('السبب')->placeholder('—'),
                ])->columns(3),
            ])->visible(fn (SmOrder $record): bool => SmOrderDisputeResource::canViewAny() && $record->disputes()->exists())->collapsible(),
            SupportCaseInfolistSection::make(),
        ]);
    }

    private static function money(string $name, string $label): TextEntry
    {
        return TextEntry::make($name)->label($label)
            ->formatStateUsing(fn ($state): string => ArabicDashboardLabels::money($state))
            ->placeholder('—');
    }
}
