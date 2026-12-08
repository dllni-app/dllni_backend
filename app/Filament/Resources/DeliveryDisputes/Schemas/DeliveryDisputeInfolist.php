<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDisputes\Schemas;

use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Models\Dispute;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class DeliveryDisputeInfolist
{
    public static function configure(Schema $schema):Schema
    {
        return $schema->components([
            Section::make('بيانات النزاع')->schema([
                TextEntry::make('description')->label('الشكوى')->columnSpanFull(),
                TextEntry::make('ticket_number')->label('رقم النزاع')->copyable(),
                TextEntry::make('category')->label('الفئة')->badge()->formatStateUsing(fn($state):string=>$state?->label()??'—'),
                TextEntry::make('status')->label('الحالة')->badge()->formatStateUsing(fn($state):string=>$state?->label()??'—'),
                TextEntry::make('resolution')->label('القرار')->badge()->formatStateUsing(fn($state):string=>$state?->label()??'—')->visible(fn (Dispute $record): bool => $record->resolution !== null),
                TextEntry::make('created_at')->label('تاريخ الفتح')->dateTime('Y-m-d H:i'),
                TextEntry::make('updated_at')->label('آخر تحديث')->dateTime('Y-m-d H:i'),
            ])->columns(3),
            Section::make('طلب التوصيل')->schema([
                TextEntry::make('booking.order_number')->label('رقم الطلب')->copyable()
                    ->url(fn (Dispute $record): ?string => $record->booking && DeliveryOrderResource::canView($record->booking) ? DeliveryOrderResource::getUrl('view', ['record' => $record->booking]) : null),
                TextEntry::make('booking.status')->label('حالة التوصيل')->badge()
                    ->formatStateUsing(fn(?string $state):string=>$state?__('delivery_company.orders.enums.status.'.$state):'—'),
                TextEntry::make('linked_support_cases')->label(__('delivery_admin.closure.support_cases'))
                    ->state(fn (Dispute $record): ?int => $record->booking?->supportCases()->count())
                    ->url(fn (Dispute $record): ?string => $record->booking && DeliveryOrderResource::canView($record->booking)
                        ? DeliveryOrderResource::getUrl('view', ['record' => $record->booking]) : null)
                    ->visible(fn (): bool => \App\Filament\Resources\SupportCases\SupportCaseResource::canViewAny()),
                TextEntry::make('booking.company.name')->label(__('delivery_admin.operations.current_company'))->placeholder('—'),
                TextEntry::make('deliveryIncidentCompany.name')->label(__('delivery_admin.operations.incident_company'))->placeholder(__('delivery_admin.operations.review_required')),
                TextEntry::make('deliveryIncidentDriver.first_name')->label('المندوب المسجل عند النزاع')->placeholder('بحاجة إلى مراجعة'),
                TextEntry::make('deliveryIncidentDriver.trust_score')->label('ثقة المندوب')->placeholder('—'),
            ])->columns(3),
            Section::make('بيانات العميل والعناوين')->collapsible()->collapsed()->schema([
                TextEntry::make('booking.customer_name')->label('العميل')->placeholder('—'),
                TextEntry::make('booking.customer_phone')->label('هاتف العميل')->copyable()->placeholder('—'),
                TextEntry::make('booking.pickup_address')->label('الاستلام')->placeholder('—')->columnSpanFull(),
                TextEntry::make('booking.dropoff_address')->label('التسليم')->placeholder('—')->columnSpanFull(),
            ])->columns(3),
        ]);
    }
}
