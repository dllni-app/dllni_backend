<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningHomeTypes\Schemas;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Support\CleaningCatalogIcons;

final class CleaningHomeTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Hidden::make('section')->default(CleaningHomeType::SECTION_PROPERTY),
            Select::make('booking_value')->label('العقار')->options([
                'villa' => 'فيلا', 'office' => 'مكتب', 'apartment' => 'شقة', 'studio' => 'استديو', 'house' => 'منزل',
                'restaurant' => 'مطعم', 'hotel' => 'فندق', 'hospital' => 'مشفى',
            ])->required()->native(false)->disabledOn('edit'),
            TextInput::make('title')->label('الاسم')->required()->maxLength(255),
            Select::make('icon_key')->label('الأيقونة')->options(fn (?CleaningHomeType $record): array => CleaningCatalogIcons::htmlOptions($record?->icon_key))
                ->allowHtml()->searchable()->native(false)->required()->default('home'),
            Toggle::make('is_active')->label('ظاهر في التطبيق')->default(true),
            Textarea::make('description')->label('الوصف')->rows(2)->maxLength(1000)->columnSpanFull(),
            \Filament\Schemas\Components\Section::make('مسودة نسب المنشأة')
                ->description('لا تؤثر هذه الإعدادات على الحجوزات أو الأسعار المنشورة قبل استيرادها إلى مسودة الكتالوج واعتمادها.')
                ->columnSpanFull()->columns(2)
                ->schema([
                    TextInput::make('area_pricing_draft.general')->label('النسبة العامة')->suffix('%')
                        ->numeric()->minValue(0)->maxValue(999999)->step(0.01),
                    TextInput::make('area_pricing_draft.regular')->label('نسبة الحوسة')->suffix('%')
                        ->helperText('فارغ: النسبة العامة. صفر: دون زيادة.')
                        ->numeric()->minValue(0)->maxValue(999999)->step(0.01),
                    TextInput::make('area_pricing_draft.deep')->label('نسبة التعزيل')->suffix('%')
                        ->helperText('فارغ: النسبة العامة. صفر: دون زيادة.')
                        ->numeric()->minValue(0)->maxValue(999999)->step(0.01),
                    TextInput::make('area_pricing_draft.materials')->label('تغير كمية المواد')->suffix('%')
                        ->numeric()->minValue(-100)->maxValue(999999)->step(0.01),
                    TextInput::make('area_pricing_draft.equipment')->label('تغير عدد المعدات')->suffix('%')
                        ->numeric()->minValue(-100)->maxValue(999999)->step(0.01),
                    \Filament\Forms\Components\Repeater::make('area_pricing_draft.dirt')
                        ->label('نسب درجات الاتساخ')->defaultItems(0)->columnSpanFull()->columns(2)
                        ->schema([
                            Select::make('level')->label('الدرجة')
                                ->options(fn (): array => \Modules\Cleaning\Models\CleaningDirtinessLevel::query()
                                    ->where('is_active', true)->orderBy('sort_order')->pluck('name', 'slug')->all())
                                ->required()->distinct()->searchable(),
                            TextInput::make('percentage')->label('النسبة')->suffix('%')
                                ->required()->numeric()->minValue(0)->maxValue(999999)->step(0.01),
                        ]),

                ]),

        ])->columns(2);
    }
}
