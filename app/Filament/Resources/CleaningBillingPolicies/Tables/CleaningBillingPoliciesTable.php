<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBillingPolicies\Tables;

use App\Filament\Support\AdminBooleanStatus;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

final class CleaningBillingPoliciesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('الاسم')->searchable(),
                TextColumn::make('billing_mode')->label('طريقة الفوترة')->badge()->formatStateUsing(fn ($state) => $state?->label()),
                AdminBooleanStatus::column('is_active')->label('نشط'),
                AdminBooleanStatus::column('is_default')->label('افتراضي'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
