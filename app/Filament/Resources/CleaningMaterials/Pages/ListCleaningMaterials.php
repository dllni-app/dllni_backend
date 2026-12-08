<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterials\Pages;

use App\Filament\Resources\CleaningMaterials\CleaningMaterialResource;
use Filament\Actions\CreateAction;
use Filament\Actions\Action;
use App\Filament\Resources\CleaningMaterialTypes\CleaningMaterialTypeResource;
use Filament\Resources\Pages\ListRecords;

final class ListCleaningMaterials extends ListRecords
{
    protected static string $resource = CleaningMaterialResource::class;
    protected function getHeaderActions(): array
    {
        return [
            Action::make('materialTypes')->label('أنواع المواد والأسعار')
                ->icon('heroicon-o-tag')->color('gray')
                ->visible(fn (): bool => CleaningMaterialTypeResource::canViewAny())
                ->url(fn (): string => CleaningMaterialTypeResource::getUrl('index')),
            CreateAction::make(),
        ];
    }
}
