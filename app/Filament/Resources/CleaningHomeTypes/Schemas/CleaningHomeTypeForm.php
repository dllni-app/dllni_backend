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
            ])->required()->native(false)->disabledOn('edit'),
            TextInput::make('title')->label('الاسم')->required()->maxLength(255),
            Select::make('icon_key')->label('الأيقونة')->options(fn (?CleaningHomeType $record): array => CleaningCatalogIcons::htmlOptions($record?->icon_key))
                ->allowHtml()->searchable()->native(false)->required()->default('home'),
            Toggle::make('is_active')->label('ظاهر في التطبيق')->default(true),
            Textarea::make('description')->label('الوصف')->rows(2)->maxLength(1000)->columnSpanFull(),
        ])->columns(2);
    }
}
