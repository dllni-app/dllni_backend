<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies\RelationManagers;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class CompanyStaffRelationManager extends RelationManager
{
    protected static string $relationship = 'staff';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.closure.staff');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryCompanyResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('user.name')->label(__('delivery_admin.closure.staff_member'))->searchable()->placeholder('—'),
            TextColumn::make('role_key')->label(__('delivery_admin.closure.role'))
                ->formatStateUsing(fn ($state) => trans()->has('delivery_company.staff.roles.'.$state) ? __('delivery_company.staff.roles.'.$state) : __('delivery_admin.closure.recorded_role')),
            AdminBooleanStatus::column('is_active')->label(__('delivery_admin.closure.active')),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
