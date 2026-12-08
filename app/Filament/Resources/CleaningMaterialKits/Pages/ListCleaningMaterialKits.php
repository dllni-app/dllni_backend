<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterialKits\Pages;

use App\Filament\Resources\CleaningMaterialKits\CleaningMaterialKitResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;

final class ListCleaningMaterialKits extends ListRecords
{
    protected static string $resource = CleaningMaterialKitResource::class;

    public function getTitle(): string
    {
        return __('cleaning_catalog.materials.workspace.preparation');
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return filled(request()->query('filters')) ? 'all' : 'active';
    }

    public function getTabs(): array
    {
        $preparing = CleaningBookingMaterialKit::PREPARING;
        $ready = CleaningBookingMaterialKit::READY;

        return [
            'active' => Tab::make(__('cleaning_catalog.materials.workspace.active'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [$preparing, $ready])),
            'preparing' => Tab::make(__('cleaning_catalog.materials.statuses.preparing'))
                ->badge(fn (): int => CleaningMaterialKitResource::getEloquentQuery()->where('status', $preparing)->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $preparing)),
            'ready' => Tab::make(__('cleaning_catalog.materials.statuses.ready'))
                ->badge(fn (): int => CleaningMaterialKitResource::getEloquentQuery()->where('status', $ready)->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $ready)),
            'all' => Tab::make(__('cleaning_catalog.materials.workspace.all')),
        ];
    }
}
