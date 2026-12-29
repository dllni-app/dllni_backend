<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemUsers\Support;

use App\Filament\Resources\SupportCases\SupportCaseResource;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class SupportCasesRelationManager extends RelationManager
{
    protected static string $relationship = 'supportCases';

    protected static ?string $title = 'الشكاوى وبلاغات الدعم';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SystemUserResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('case_number')
                ->label('رقم الشكوى')
                ->searchable()
                ->url(fn ($record): ?string => SupportCaseResource::canView($record)
                    ? SupportCaseResource::getUrl('view', ['record' => $record])
                    : null),
            TextColumn::make('kind')
                ->label('النوع')
                ->badge()
                ->formatStateUsing(fn ($state): string => is_object($state) && method_exists($state, 'label') ? (string) $state->label() : (string) ($state ?? '—')),
            TextColumn::make('status')
                ->label('الحالة')
                ->badge()
                ->formatStateUsing(fn ($state): string => is_object($state) && method_exists($state, 'label') ? (string) $state->label() : (string) ($state ?? '—')),
            TextColumn::make('description')
                ->label('الوصف')
                ->limit(100)
                ->wrap(),
            TextColumn::make('created_at')
                ->label('تاريخ البلاغ')
                ->dateTime('Y-m-d H:i')
                ->sortable(),
        ])->defaultSort('created_at', 'desc')->paginationPageOptions([10, 25, 50]);
    }
}
