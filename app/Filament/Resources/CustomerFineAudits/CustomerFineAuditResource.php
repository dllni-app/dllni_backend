<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerFineAudits;

use App\Filament\Resources\CustomerFineAudits\Pages\ListCustomerFineAudits;
use App\Models\CustomerFineAudit;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

final class CustomerFineAuditResource extends Resource
{
    protected static ?string $model = CustomerFineAudit::class;

    public static function canViewAny(): bool
    {
        return \App\Services\Fines\CustomerFineAccess::allows('audit');
    }

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }
    public static function getNavigationLabel(): string { return 'سجل غرامات العملاء'; }
    public static function getModelLabel(): string { return 'حركة غرامة'; }
    public static function getPluralModelLabel(): string { return 'سجل غرامات العملاء'; }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('fine_id')->label('الغرامة')->searchable(),
            TextColumn::make('actor_id')->label('الموظف'),
            TextColumn::make('action')->label('الإجراء')->searchable(),
            TextColumn::make('reason')->label('المبرر'),
            TextColumn::make('created_at')->label('التاريخ')->dateTime()->sortable(),
        ])->defaultSort('id', 'desc')->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('fine_id')->label('الغرامة'),
            TextEntry::make('actor_id')->label('الموظف'),
            TextEntry::make('action')->label('الإجراء'),
            TextEntry::make('reason')->label('المبرر'),
            TextEntry::make('before')->label('قبل التعديل')->formatStateUsing(fn ($state) => json_encode($state, JSON_UNESCAPED_UNICODE)),
            TextEntry::make('after')->label('بعد التعديل')->formatStateUsing(fn ($state) => json_encode($state, JSON_UNESCAPED_UNICODE)),
            TextEntry::make('created_at')->label('التاريخ')->dateTime(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCustomerFineAudits::route('/')];
    }
}
