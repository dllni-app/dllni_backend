<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantDisputes\Schemas;

use BackedEnum;
use Filament\Infolists\Components\Section;
use App\Filament\Resources\Orders\OrderResource;
use App\Services\Payments\OperationalCustomerPayment;
use Modules\Resturants\Models\RestaurantOrderDispute;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Modules\Resturants\Enums\RestaurantDisputeStatus;

final class RestaurantOrderDisputeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('بيانات النزاع')
                    ->schema([
                        TextEntry::make('ticket_number')->label('رقم التذكرة'),
                        TextEntry::make('order.order_number')->label('رقم الطلب')->url(fn (RestaurantOrderDispute $record): ?string => $record->order && OrderResource::canView($record->order) ? OrderResource::getUrl('view', ['record' => $record->order]) : null),
                        TextEntry::make('order.restaurant.name')->label('المطعم'),
                        TextEntry::make('description')->label('وصف الشكوى')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('user.name')->label('تم الفتح بواسطة'),
                        TextEntry::make('status')
                            ->label('الحالة')
                            ->formatStateUsing(function ($state): string {
                                $value = $state instanceof RestaurantDisputeStatus ? $state->value : $state;

                                return __('restaurant_admin.enums.dispute_status.'.($value ?? 'open'));
                            }),
                        TextEntry::make('resolution_type')
                            ->label('القرار')
                            ->formatStateUsing(function ($state): string {
                                $value = $state instanceof BackedEnum ? $state->value : $state;

                                return $value ? __('restaurant_admin.enums.resolution_type.'.$value) : '-';
                            }),
                        TextEntry::make('payout_hold_status')
                            ->label('حالة التجميد المسجلة (ليست حركة مالية)')
                            ->formatStateUsing(function ($state): string {
                                $value = $state instanceof BackedEnum ? $state->value : $state;

                                return __('restaurant_admin.enums.payout_hold_status.'.($value ?? 'held'));
                            }),
                        TextEntry::make('refund_amount')->label('مبلغ الاسترداد المسجل')->money(config('app.currency', 'SYP')),
                        TextEntry::make('deduction_amount')->label('مبلغ الخصم المسجل')->money(config('app.currency', 'SYP')),
                        TextEntry::make('resolvedBy.name')->label('تم الحل بواسطة')->placeholder('-'),
                        TextEntry::make('resolved_at')->label('تاريخ الحل')->dateTime('Y-m-d H:i')->placeholder('-'),
                        TextEntry::make('admin_note')->label('ملاحظة الأدمن')->placeholder('-'),
                    ])
                    ->columns(3),
                Section::make('الدفع والطلب')->description('الحالة من سجلات الدفع الفعلية. القرارات المالية تحتاج إجراءً مالياً معتمداً؛ لا تنفذ هذه الصفحة استرداداً أو خصماً.')->schema([
                    TextEntry::make('order.total_amount')->label('إجمالي الطلب')->money(config('app.currency', 'SYP')),
                    TextEntry::make('payment_summary')->label('حالة الدفع')->state(fn (RestaurantOrderDispute $record): string => $record->order ? OperationalCustomerPayment::merchant($record->order)['labelAr'] : 'غير متاح')->badge(),
                ])->columns(2),
            ]);
    }
}
