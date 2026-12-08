<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningEquipmentReservations\Pages;

use App\Filament\Resources\CleaningEquipmentReservations\CleaningEquipmentReservationResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

final class ListCleaningEquipmentReservations extends ListRecords
{
    protected static string $resource = CleaningEquipmentReservationResource::class;

    public function getTitle(): string
    {
        return __('cleaning_catalog.materials.workspace.custody');
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return filled(request()->query('filters')) ? 'all' : 'active';
    }

    public function getTabs(): array
    {
        $returnReview = ['return_pending_confirmation', 'failure_pending_confirmation'];

        return [
            'active' => Tab::make(__('cleaning_catalog.materials.workspace.active'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', ['reserved', 'handed_over', 'acknowledged', ...$returnReview])),
            'reserved' => Tab::make(__('cleaning_catalog.materials.workspace.awaiting_handover'))
                ->badge(fn (): int => CleaningEquipmentReservationResource::getEloquentQuery()->where('status', 'reserved')->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'reserved')),
            'return_review' => Tab::make(__('cleaning_catalog.materials.fields.awaiting_return_review'))
                ->badge(fn (): int => CleaningEquipmentReservationResource::getEloquentQuery()->whereIn('status', $returnReview)->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', $returnReview)),
            'all' => Tab::make(__('cleaning_catalog.materials.workspace.all')),
        ];
    }
}
