<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningHomeTypes\Tables;

use App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Cleaning\Models\CleaningHomeType;

final class CleaningHomeTypesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ViewColumn::make('icon_key')->label('الأيقونة')
                    ->state(fn (CleaningHomeType $record): string => $record->icon_key ?: $record->booking_value)
                    ->view('filament.cleaning-admin.catalog-icon'),
                TextColumn::make('title')
                    ->label('الاسم')
                    ->searchable()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('ظاهر')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('آخر تعديل')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->searchPlaceholder('ابحث بالاسم')
            ->defaultSort('sort_order')
            ->reorderable('sort_order', CleaningHomeTypeResource::canReorderTypes())
            ->reorderRecordsTriggerAction(
                fn (Action $action, bool $isReordering): Action => $action
                    ->button()
                    ->label($isReordering ? 'إنهاء تغيير الترتيب' : 'تغيير الترتيب بالسحب والإفلات'),
            )
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('ظاهر في التطبيق'),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->url(fn (CleaningHomeType $record): string => CleaningHomeTypeResource::getUrl('edit', ['record' => $record])),
                DeleteAction::make()
                    ->label('حذف')
                    ->requiresConfirmation()
                    ->modalDescription('سيختفي النوع من التطبيق، وتبقى الطلبات السابقة محفوظة دون تغيير.'),
            ])
            ->emptyStateHeading('لا توجد عقارات');
    }
}
