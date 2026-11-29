<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningV3VisitDispatches;

use App\Filament\Clusters\CleaningOperationsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningV3VisitDispatches\Pages\ListCleaningV3VisitDispatches;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningV3VisitDispatch;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3VisitDispatchService;

final class CleaningV3VisitDispatchResource extends Resource
{
    protected static ?string $model = CleaningV3VisitDispatch::class;

    protected static ?string $cluster = CleaningOperationsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 9;

    public static function shouldRegisterNavigation(): bool
    {
        // Preserve the narrower legacy dispatch-only permission without granting
        // those users access to the full booking workspace.
        return static::canViewAny() && ! CleaningBookingResource::canViewAny();
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_admin.dispatch.title');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_admin.dispatch.record');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_admin.dispatch.title');
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'Super Admin']) === true
            || auth()->user()?->can('cleaning-v3-dispatch.view') === true;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereNull('resolved_at')
            ->whereIn('id', array_keys(app(CleaningOperationsReportingService::class)->openV3DispatchBookings(includeReschedule: true)))
            ->with('session.booking');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('session.booking.booking_number')
                    ->label(__('cleaning_admin.dispatch.booking'))
                    ->url(fn (CleaningV3VisitDispatch $record): ?string => $record->session?->booking !== null
                        && CleaningBookingResource::canView($record->session->booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record->session->booking]) : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('session.sequence')
                    ->label(__('cleaning_admin.dispatch.sequence'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.scheduled_date')
                    ->label(__('cleaning_admin.dispatch.appointment'))
                    ->date('Y-m-d')
                    ->description(fn (CleaningV3VisitDispatch $record): string => mb_substr((string) $record->session?->scheduled_time, 0, 5)),
                TextColumn::make('team')
                    ->label(__('cleaning_admin.dispatch.team'))
                    ->extraAttributes(['dir' => 'ltr', 'style' => 'unicode-bidi:isolate'])
                    ->state(static function (CleaningV3VisitDispatch $record): string {
                        $dispatch = app(CleaningV3VisitDispatchService::class)->project($record->session);
                        return $dispatch['acceptedWorkers'].' / '.$dispatch['requiredWorkers'];
                    })
                    ->badge()->color('warning'),
                TextColumn::make('dispatch_status')
                    ->label(__('cleaning_admin.dispatch.status'))
                    ->state(fn (CleaningV3VisitDispatch $record): string => app(CleaningV3VisitDispatchService::class)->project($record->session)['dispatchStatus'])
                    ->formatStateUsing(fn (string $state): string => __('cleaning_admin.dispatch.states.'.$state))
                    ->badge()
                    ->color(fn (string $state): string => $state === 'reschedule_required' ? 'danger' : ($state === 'escalated' ? 'warning' : 'info')),
                TextColumn::make('deadline_at')
                    ->label(__('cleaning_admin.dispatch.deadline'))
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
                TextColumn::make('escalated_at')
                    ->label(__('cleaning_admin.dispatch.escalation'))
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('cleaning_admin.booking_workspace.created'))
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->emptyStateHeading(__('cleaning_admin.dispatch.empty'))
            ->emptyStateDescription(__('cleaning_admin.dispatch.empty_description'))
            ->defaultSort('deadline_at', 'asc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCleaningV3VisitDispatches::route('/'),
        ];
    }

}
