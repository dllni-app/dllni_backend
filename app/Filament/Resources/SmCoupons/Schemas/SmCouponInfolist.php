<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmCoupons\Schemas;

use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

final class SmCouponInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('supermarket_admin.coupons'))
                    ->schema([
                        TextEntry::make('store.name')->label(__('supermarket_admin.infolist.name'))->placeholder('—'),
                        TextEntry::make('code')->label(__('supermarket_admin.form.code')),
                        TextEntry::make('effective_status')->label('الحالة')->badge()->state(fn ($record) => ! $record->is_active ? 'متوقف' : ($record->ends_at?->isPast() ? 'منتهٍ' : ($record->starts_at?->isFuture() ? 'مجدول' : 'نشط'))),
                        TextEntry::make('discount_display')->label('الخصم')->state(fn ($record) => $record->type === 'percentage' ? ($record->percent ?? $record->value).'%' : \App\Filament\Support\ArabicDashboardLabels::money($record->value)),
                        TextEntry::make('min_order_amount')->label('الحد الأدنى للطلب')->money(config('app.currency', 'SYP'))->placeholder('—'),
                        TextEntry::make('max_discount_amount')->label('أقصى خصم')->money(config('app.currency', 'SYP'))->placeholder('—'),
                        TextEntry::make('used_count')->label('مرات الاستخدام'),
                        TextEntry::make('usage_limit')->label('حد الاستخدام')->placeholder('غير محدود'),
                        TextEntry::make('starts_at')->label(__('supermarket_admin.form.starts_at'))->dateTime('Y-m-d H:i')->placeholder('—'),
                        TextEntry::make('ends_at')->label(__('supermarket_admin.form.ends_at'))->dateTime('Y-m-d H:i')->placeholder('—'),
                    ])
                    ->columns(2),
            ]);
    }
}
