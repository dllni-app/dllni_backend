<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryCompanySettings\Tables;

use App\Filament\Support\AdminBooleanStatus;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

final class DeliveryCompanySettingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('delivery_company.company.fields.name')),
                TextColumn::make('phone')->label(__('delivery_company.company.fields.phone'))->placeholder('—'),
                TextColumn::make('email')->label(__('delivery_company.company.fields.email'))->placeholder('—'),
                AdminBooleanStatus::column('is_active')->label(__('delivery_company.company.fields.is_active')),
                AdminBooleanStatus::column('is_suspended')->label(__('delivery_company.company.fields.is_suspended')),
                TextColumn::make('financial_limit')
                    ->label(__('delivery_company.company.fields.financial_limit'))
                    ->visible(fn (): bool => auth()->user()?->can('delivery_financial.view') ?? false)
                    ->money('SYP'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
