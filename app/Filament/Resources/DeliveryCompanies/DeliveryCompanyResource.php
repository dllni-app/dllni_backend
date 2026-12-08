<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies;

use App\Filament\Resources\DeliveryCompanies\Pages\ListDeliveryCompanies;
use App\Filament\Support\AdminDeliveryAccess;
use App\Filament\Resources\DeliveryCompanies\Pages\ViewDeliveryCompany;
use App\Filament\Resources\DeliveryCompanies\Schemas\DeliveryCompanyInfolist;
use App\Filament\Resources\DeliveryCompanies\Tables\DeliveryCompaniesTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Delivery\Models\DeliveryCompany;

final class DeliveryCompanyResource extends Resource
{
    protected static ?string $model = DeliveryCompany::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::delivery();
    }

    public static function getNavigationLabel(): string
    {
        return __('delivery_admin.companies.nav_label');
    }

    public static function getModelLabel(): string
    {
        return __('delivery_admin.companies.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('delivery_admin.companies.plural');
    }

    public static function infolist(Schema $schema): Schema
    {
        return DeliveryCompanyInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DeliveryCompaniesTable::configure($table);
    }

    public static function canViewAny(): bool
    {
        return self::hasPermission('delivery_companies.view');
    }

    public static function canView(Model $record): bool
    {
        return self::hasPermission('delivery_companies.view');
    }

    public static function getRelations(): array
    {
        return [RelationManagers\CompanyStaffRelationManager::class, RelationManagers\CompanyGovernanceRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveryCompanies::route('/'),
            'view' => ViewDeliveryCompany::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['owner'])->withCount([
                'staff', 'drivers',
                'drivers as available_drivers_count' => fn (Builder $query) => \Modules\Delivery\Support\DeliveryWorkEligibility::availableAcrossCompanies($query),
                'drivers as restricted_drivers_count' => fn (Builder $query) => \Modules\Delivery\Support\DeliveryWorkEligibility::driverStatusQuery($query, 'restricted', null),
                'orders as active_orders_count' => fn (Builder $query) => $query->activeAssignment(),
                'orders as custody_orders_count' => fn (Builder $query) => \Modules\Delivery\Support\DeliveryOperationalAttention::outstandingCustody($query),
                'orders as stopped_orders_count' => fn (Builder $query) => $query->where('status', 'stopped'),
            ])->withExists(['financialAccounts as financially_restricted' => fn (Builder $account) => $account->where(fn (Builder $query) => $query
                ->where(fn (Builder $hold) => $hold->where('is_suspended', true)->where('suspension_reason', 'financial'))
                ->orWhere(fn (Builder $limit) => $limit->where('financial_limit', '>', 0)->whereColumn('current_balance', '>=', 'financial_limit')))])
            ->when(AdminDeliveryAccess::allows('platform_finance.view'), fn (Builder $query) => $query->with('financialAccounts'));
    }

    private static function hasPermission(string $permission): bool
    {
        return AdminDeliveryAccess::allows($permission);
    }
}
