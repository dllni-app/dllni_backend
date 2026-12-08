<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmStores\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Modules\Supermarket\Models\SmStore;

final class SmStoreInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('المتجر')->schema([
                TextEntry::make('name')->label('اسم المتجر'),
                TextEntry::make('owner.name')->label('المالك')->placeholder('—'),
                TextEntry::make('effective_status')->label('الحالة')->badge()
                    ->state(fn (SmStore $record): string => $record->suspension_until?->isFuture() ? 'معلق' : ($record->is_active ? 'نشط' : 'غير نشط'))
                    ->color(fn (string $state): string => match ($state) {'نشط' => 'success', 'معلق' => 'warning', default => 'gray'}),
                TextEntry::make('phone')->label('هاتف المتجر')->placeholder('—'),
                TextEntry::make('city')->label('المدينة')->placeholder('—'),
                TextEntry::make('address')->label('العنوان')->placeholder('—'),
                TextEntry::make('suspension_until')->label('التعليق حتى')->dateTime()->visible(fn (SmStore $record): bool => $record->suspension_until?->isFuture() ?? false),
                TextEntry::make('average_rating')->label('التقييم')->placeholder('—'),
                TextEntry::make('trust_score')->label('نقاط الثقة')->suffix(' / 100'),
            ])->columns(3),
            Section::make('معلومات إضافية')->schema([
                TextEntry::make('email')->label('بريد المتجر')->placeholder('—'),
                TextEntry::make('owner.phone')->label('هاتف المالك')->placeholder('—'),
                TextEntry::make('owner.email')->label('بريد المالك')->placeholder('—'),
                TextEntry::make('neighborhood')->label('الحي')->placeholder('—'),
                TextEntry::make('warning_count')->label('عدد التحذيرات'),
                TextEntry::make('total_reviews')->label('عدد التقييمات'),
                TextEntry::make('is_featured')->label('متجر مميز')->formatStateUsing(fn (?bool $state): string => $state ? 'نعم' : 'لا'),
            ])->columns(3)->collapsible()->collapsed(),
        ]);
    }
}
