<?php

declare(strict_types=1);

namespace App\Filament\Resources\SmStores\Pages;

use App\Filament\Resources\SmStores\SmStoreResource;
use App\Filament\Resources\SmStoreDocuments\SmStoreDocumentResource;
use App\Filament\Resources\SmStoreTrustLogs\SmStoreTrustLogResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

final class ListSmStores extends ListRecords
{
    protected static string $resource = SmStoreResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('documents')->label(SmStoreDocumentResource::getNavigationLabel())
                ->url(SmStoreDocumentResource::getUrl('index'))->visible(SmStoreDocumentResource::canViewAny()),
            Action::make('trust_history')->label(SmStoreTrustLogResource::getNavigationLabel())
                ->url(SmStoreTrustLogResource::getUrl('index'))->visible(SmStoreTrustLogResource::canViewAny()),
        ];
    }
}
