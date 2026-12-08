<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterialMovements;

use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningMaterialMovements\Pages\ListCleaningMaterialMovements;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningMaterialInventoryMovement;

final class CleaningMaterialMovementResource extends Resource
{
    protected static ?string $model = CleaningMaterialInventoryMovement::class;

    protected static ?string $cluster = CleaningMaterialsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 16;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.movements');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singulars.movement');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.movements');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('material.name')->label(__('cleaning_catalog.materials.fields.material'))->searchable(),
                TextColumn::make('movement_type')->label(__('cleaning_catalog.materials.fields.movement_type'))->badge()->formatStateUsing(fn (string $state): string => __('cleaning_catalog.materials.statuses.'.$state))->sortable(),
                TextColumn::make('quantity_delta')->label(__('cleaning_catalog.materials.fields.quantity_delta'))->numeric(decimalPlaces: 3)
                    ->suffix(fn (CleaningMaterialInventoryMovement $record): string => ' '.($record->bookingMaterial?->unit?->symbol ?? $record->material?->materialType?->unit?->symbol ?? '')),
                TextColumn::make('bookingMaterial.booking.booking_number')->label(__('cleaning_catalog.materials.fields.booking'))
                    ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state))
                    ->url(fn (CleaningMaterialInventoryMovement $record): ?string => ($booking = $record->bookingMaterial?->booking) && CleaningBookingResource::canView($booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $booking]) : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('bookingMaterial.booking', fn (Builder $b) => $b->where('booking_number', 'like', '%'.ltrim($search, '#').'%')))
                    ->placeholder('—'),
                TextColumn::make('note')->label(__('cleaning_catalog.materials.fields.notes'))->limit(65)->placeholder('—')->tooltip(fn (CleaningMaterialInventoryMovement $record): ?string => $record->note),
                TextColumn::make('created_at')->label(__('cleaning_catalog.materials.fields.created_at'))->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('cleaning_material_id')->label(__('cleaning_catalog.materials.fields.material'))->relationship('material', 'name')->searchable()->preload(),
                SelectFilter::make('movement_type')
                    ->label(__('cleaning_catalog.materials.fields.movement_type'))
                    ->options([
                        'reserved' => __('cleaning_catalog.materials.statuses.reserved'),
                        'released' => __('cleaning_catalog.materials.statuses.released'),
                        'consumed' => __('cleaning_catalog.materials.statuses.consumed'),
                        'adjusted' => __('cleaning_catalog.materials.statuses.adjusted'),
                        'returned_unused' => __('cleaning_catalog.materials.statuses.returned_unused'),
                        'damaged' => __('cleaning_catalog.materials.statuses.damaged'),
                        'lost' => __('cleaning_catalog.materials.statuses.lost'),
                    ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningMaterialMovements::route('/')];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['material.materialType.unit', 'bookingMaterial.booking', 'bookingMaterial.unit']);
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can('pricing.view'));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }
}
