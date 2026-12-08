<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies\RelationManagers;

use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class CompanyGovernanceRelationManager extends RelationManager
{
    protected static string $relationship = 'governanceActivities';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('delivery_admin.closure.governance_history');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return DeliveryCompanyResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('description')->label(__('delivery_admin.operations.outcome'))
                ->formatStateUsing(fn ($state) => match ($state) {
                    'delivery_company_dispatch_paused' => __('delivery_admin.governance.paused'),
                    'delivery_company_dispatch_resumed' => __('delivery_admin.governance.resumed'),
                    default => __('delivery_admin.closure.recorded_action'),
                }),
            TextColumn::make('causer.name')->label(__('delivery_admin.operations.actor'))->placeholder('—'),
            TextColumn::make('properties.reason')->label(__('delivery_admin.governance.reason'))->wrap(),
            TextColumn::make('created_at')->label(__('delivery_admin.operations.time'))->dateTime('Y-m-d H:i:s'),
        ])->defaultSort('id', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
