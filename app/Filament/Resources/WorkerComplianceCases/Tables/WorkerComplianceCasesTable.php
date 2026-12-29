<?php

declare(strict_types=1);

namespace App\Filament\Resources\WorkerComplianceCases\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\WorkerComplianceReviewCase;

final class WorkerComplianceCasesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('worker.first_name')
                    ->label(__('worker_compliance.fields.worker'))
                    ->formatStateUsing(fn (string $state, WorkerComplianceReviewCase $record): string => $record->worker->user?->name ?: $state)
                    ->description(fn (WorkerComplianceReviewCase $record): string => (string) ($record->worker?->user?->phone ?: 'لا يوجد هاتف'))
                    ->searchable(query: static fn (Builder $query, string $search): Builder => $query->whereHas('worker', static fn (Builder $workerQuery): Builder => $workerQuery->where(static fn (Builder $nameQuery): Builder => $nameQuery
                        ->where('first_name', 'like', "%{$search}%")
                        ->orWhereHas('user', static fn (Builder $userQuery): Builder => $userQuery->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))))),
                TextColumn::make('booking.customer.name')
                    ->label(__('worker_compliance.fields.nearby_customer'))
                    ->description(fn (WorkerComplianceReviewCase $record): string => (string) ($record->booking?->customer?->phone ?: 'لا يوجد هاتف'))
                    ->searchable()
                    ->placeholder('—'),
                TextColumn::make('observation_started_at')->label(__('worker_compliance.fields.observation_start'))->dateTime('Y/m/d H:i')->sortable(),
                TextColumn::make('observation_ended_at')->label(__('worker_compliance.fields.observation_end'))->dateTime('Y/m/d H:i')->sortable(),
                TextColumn::make('observed_duration')
                    ->label(__('worker_compliance.fields.duration'))
                    ->state(fn (WorkerComplianceReviewCase $record): string => $record->observedDurationLabel()),
            ])
            ->emptyStateHeading(__('worker_compliance.empty'))
            ->defaultSort('observation_started_at', 'desc')
            ->recordUrl(fn (WorkerComplianceReviewCase $record): string => route('filament.admin.resources.worker-compliance-cases.view', ['record' => $record]));
    }
}
