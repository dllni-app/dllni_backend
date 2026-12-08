<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningAutomationRules\Tables;

use App\Filament\Support\AdminBooleanStatus;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

final class CleaningAutomationRulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('الاسم')->searchable(),
                TextColumn::make('type')
                    ->label('النوع')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state
                        ? __('cleaning_admin.automation.types.'.$state)
                        : '—'),
                AdminBooleanStatus::column('is_active')->label('نشط'),
                TextColumn::make('created_at')->label('تاريخ الإنشاء')->since(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
