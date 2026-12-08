<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningSpecialServiceEquipment;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningSpecialServiceEquipment\Pages\CreateCleaningSpecialServiceEquipment;
use App\Filament\Resources\CleaningSpecialServiceEquipment\Pages\EditCleaningSpecialServiceEquipment;
use App\Filament\Resources\CleaningSpecialServiceEquipment\Pages\ListCleaningSpecialServiceEquipment;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use App\Filament\Resources\CleaningEquipmentReservations\CleaningEquipmentReservationResource;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;
use Modules\Cleaning\Services\CleaningEquipmentHandoverService;

final class CleaningSpecialServiceEquipmentResource extends Resource
{
    protected static ?string $model = CleaningSpecialServiceEquipment::class;

    protected static ?string $cluster = CleaningMaterialsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 15;

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.equipment');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singulars.equipment');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.equipment');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('cleaning_catalog.materials.fields.name'))->required(),
            TextInput::make('asset_code')->label(__('cleaning_catalog.materials.fields.asset'))->unique(ignoreRecord: true)->maxLength(64),
            Select::make('status')->label(__('cleaning_catalog.materials.fields.status'))->required()->options([
                'available' => __('cleaning_catalog.materials.statuses.available'),
                'maintenance' => __('cleaning_catalog.materials.statuses.maintenance'),
                'broken' => __('cleaning_catalog.materials.statuses.broken'),
            ])->default('available')->disabled(fn (?CleaningSpecialServiceEquipment $record): bool => in_array($record?->status, ['reserved', 'handed_over', 'in_use', 'lost'], true)),
            TextInput::make('buffer_before_minutes')->label(__('cleaning_catalog.materials.fields.buffer_before'))->numeric()->minValue(0)->default(0),
            TextInput::make('buffer_after_minutes')->label(__('cleaning_catalog.materials.fields.buffer_after'))->numeric()->minValue(0)->default(0),
            Toggle::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active'))->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('cleaning_catalog.materials.fields.name'))->searchable()->sortable(),
            TextColumn::make('asset_code')->label(__('cleaning_catalog.materials.fields.asset'))->searchable(),
            TextColumn::make('status')->label(__('cleaning_catalog.materials.fields.status'))->badge()->formatStateUsing(fn (string $state): string => __('cleaning_catalog.materials.statuses.'.$state))->sortable(),
            TextColumn::make('buffer_before_minutes')->label(__('cleaning_catalog.materials.fields.buffer_before'))->suffix(' '.__('cleaning_catalog.materials.fields.minutes'))->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('buffer_after_minutes')->label(__('cleaning_catalog.materials.fields.buffer_after'))->suffix(' '.__('cleaning_catalog.materials.fields.minutes'))->toggleable(isToggledHiddenByDefault: true),
            AdminBooleanStatus::column('is_active', 'is_available')->label(__('cleaning_catalog.materials.fields.is_active')),
        ])->filters([
            SelectFilter::make('status')->label(__('cleaning_catalog.materials.fields.status'))->options(collect(['available', 'reserved', 'handed_over', 'in_use', 'maintenance', 'broken', 'lost'])->mapWithKeys(fn (string $state): array => [$state => __('cleaning_catalog.materials.statuses.'.$state)])->all()),
            TernaryFilter::make('is_active')->label(__('cleaning_catalog.materials.fields.is_active')),
        ])->recordActions([
            EditAction::make(),
            Action::make('reservations')
                ->label(__('cleaning_catalog.materials.equipment_reservations'))
                ->icon('heroicon-o-calendar-days')
                ->visible(fn (): bool => CleaningEquipmentReservationResource::canViewAny())
                ->url(fn (CleaningSpecialServiceEquipment $record): string => CleaningEquipmentReservationResource::getUrl('index', [
                    'filters' => ['cleaning_special_service_equipment_id' => ['value' => $record->id]],
                ])),
            Action::make('recover')
                ->label('إعادة المعدة المفقودة للمخزون')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (CleaningSpecialServiceEquipment $record): bool => self::allowed('bookings.update') && $record->status === 'lost')
                ->requiresConfirmation()
                ->form([Textarea::make('note')->label('محضر العثور والفحص')->required()->maxLength(2000)])
                ->action(function (CleaningSpecialServiceEquipment $record, array $data): void {
                    app(CleaningEquipmentHandoverService::class)->recoverLostEquipment($record, auth()->user(), $data['note']);
                    Notification::make()->title('تمت إعادة المعدة بعد توثيق العثور عليها')->success()->send();
                }),
        ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningSpecialServiceEquipment::route('/'), 'create' => CreateCleaningSpecialServiceEquipment::route('/create'), 'edit' => EditCleaningSpecialServiceEquipment::route('/{record}/edit')];
    }

    public static function canViewAny(): bool
    {
        return self::allowed('pricing.view');
    }

    public static function canCreate(): bool
    {
        return self::allowed('pricing.create');
    }

    public static function canEdit(Model $record): bool
    {
        return self::allowed('pricing.update');
    }

    public static function canDelete(Model $record): bool
    {
        return self::allowed('pricing.delete');
    }

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
