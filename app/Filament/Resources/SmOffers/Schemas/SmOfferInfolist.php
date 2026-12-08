<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmOffers\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

final class SmOfferInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('supermarket_admin.offers'))
                    ->schema([
                        TextEntry::make('store.name')->label(__('supermarket_admin.infolist.name'))->placeholder('—'),
                        TextEntry::make('name')->label(__('supermarket_admin.infolist.product_name')),
                        TextEntry::make('promotion_type')->label('آلية العرض')->formatStateUsing(fn ($state) => $state === 'buy_x_get_y' ? 'اشترِ واحصل' : 'خصم منتج'),
                        TextEntry::make('buy_quantity')->label('كمية الشراء')->placeholder('—')->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('reward_quantity')->label('كمية المكافأة')->placeholder('—')->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('reward_type')->label('نوع المكافأة')->placeholder('—')->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('reward_discount_percent')->label('نسبة خصم المكافأة')->suffix('%')->placeholder('—')->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('max_applications_per_order')->label('حد التكرار')->placeholder('دون حد إضافي')->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('rewardProducts.name')->label('منتجات المكافأة')->badge()->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('recorded_usage')->label('طلبات استفادت فعلياً')->state(fn ($record) => DB::table('sm_order_promotion_applications')->where('original_offer_id', $record->id)->where('store_id', $record->store_id)->where('status', 'applied')->distinct()->count('order_id'))->visible(fn ($record) => $record->promotion_type === 'buy_x_get_y'),
                        TextEntry::make('effective_status')->label('الحالة')->state(fn ($record) => $record->promotionAttributes()['status'])->formatStateUsing(fn ($state) => match ($state) {'active' => 'نشط', 'paused' => 'متوقف', 'expired' => 'منتهٍ', 'scheduled' => 'مجدول', default => $state})->badge(),
                        TextEntry::make('discount_display')->label('الخصم')->state(fn ($record): string => match (mb_strtolower(mb_trim((string) $record->offer_type))) {
                            'percent' => ($record->discount_percent ?? 0).'%',
                            'value' => \App\Filament\Support\ArabicDashboardLabels::money($record->discount_value),
                            default => '—',
                        })->visible(fn ($record) => $record->promotion_type !== 'buy_x_get_y'),
                        TextEntry::make('offerProducts.product.name')->label('المنتجات المشمولة')->listWithLineBreaks(),
                        TextEntry::make('starts_at')->label(__('supermarket_admin.form.starts_at'))->dateTime('Y-m-d H:i')->placeholder('—'),
                        TextEntry::make('ends_at')->label(__('supermarket_admin.form.ends_at'))->dateTime('Y-m-d H:i')->placeholder('—'),
                    ])
                    ->columns(2),
            ]);
    }
}
