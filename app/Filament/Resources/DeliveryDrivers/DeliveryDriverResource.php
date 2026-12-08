<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDrivers;

use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\DeliveryDrivers\Pages\ListDeliveryDrivers;
use App\Filament\Resources\DeliveryDrivers\Pages\ViewDeliveryDriver;
use App\Filament\Resources\DeliveryDrivers\Schemas\DeliveryDriverInfolist;
use App\Filament\Resources\DeliveryDrivers\Tables\DeliveryDriversTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Delivery\Models\DeliveryDriver;

final class DeliveryDriverResource extends Resource
{
    use AuthorizesPlatformAdminResource;

    protected static ?string $model = DeliveryDriver::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $navigationLabel = 'مندوبي التوصيل';

    protected static ?int $navigationSort = 4;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::delivery();
    }

    public static function getModelLabel(): string
    {
        return __('admin_resources.delivery_driver.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin_resources.delivery_driver.plural');
    }

    public static function getNavigationTooltip(): ?string
    {
        return 'متابعة حالة المندوبين والثقة وآخر ظهور وموقع عبر جميع شركات التوصيل.';
    }

    public static function infolist(Schema $schema): Schema
    {
        return DeliveryDriverInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DeliveryDriversTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'company',
            'user',
            'latestLocation',
            'orders' => fn ($orders) => $orders->activeAssignment()->latest('updated_at')->latest('id'),
        ])->withExists([
            'company as company_accepts_work' => fn (Builder $company) => \Modules\Delivery\Support\DeliveryWorkEligibility::companyAcceptsWorkQuery($company),
            'orders as has_active_assignment' => fn (Builder $orders) => $orders->activeAssignment(),
        ])->withCount([
            'orders',
            'trustLogs',
        ]);
    }

    public static function canViewAny(): bool
    {
        return \App\Filament\Support\AdminDeliveryAccess::allows('platform_delivery_operations.view');
    }

    public static function canView(Model $record): bool
    {
        return \App\Filament\Support\AdminDeliveryAccess::allows('platform_delivery_operations.view');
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

    public static function getRelations(): array
    {
        return [
            RelationManagers\DriverOrdersRelationManager::class,
            RelationManagers\DriverTrustLogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveryDrivers::route('/'),
            'view' => ViewDeliveryDriver::route('/{record}'),
        ];
    }
}
