<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningScheduleChangeRequests;

use App\Filament\Clusters\CleaningOperationsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningScheduleChangeRequests\Pages\ListCleaningScheduleChangeRequests;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningScheduleChangeRequest;

final class CleaningScheduleChangeRequestResource extends Resource
{
    protected static ?string $model = CleaningScheduleChangeRequest::class;

    protected static ?string $cluster = CleaningOperationsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 18;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::cleaning();
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.schedule_changes');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singulars.schedule_change');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.schedule_changes');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('booking.booking_number')->label(__('cleaning_catalog.materials.fields.booking'))
                    ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state))
                    ->url(fn (CleaningScheduleChangeRequest $record): ?string => $record->booking && CleaningBookingResource::canView($record->booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record->booking]) : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('booking', fn (Builder $booking) => $booking->where('booking_number', 'like', '%'.ltrim($search, '#').'%')))
                    ->sortable()->placeholder('—'),
                TextColumn::make('customer.name')->label(__('cleaning_catalog.materials.fields.customer'))->searchable(),
                TextColumn::make('change_type')->label(__('cleaning_catalog.materials.fields.change_type'))->badge()->formatStateUsing(fn (string $state): string => __('cleaning_catalog.materials.change_types.'.$state)),
                TextColumn::make('status')->label(__('cleaning_catalog.materials.fields.status'))->badge()->formatStateUsing(fn (string $state): string => __('cleaning_catalog.materials.statuses.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'applied', 'resolved' => 'success', 'pending' => 'warning', 'rejected' => 'danger', default => 'gray',
                    })->sortable(),
                TextColumn::make('proposed_schedule')->label(__('cleaning_admin.support_workspace.new_schedule'))
                    ->state(fn (CleaningScheduleChangeRequest $record): string => self::scheduleLabel($record->proposed_snapshot))
                    ->description(fn (CleaningScheduleChangeRequest $record): string => __('cleaning_admin.support_workspace.old_schedule').': '.self::scheduleLabel($record->before_snapshot))
                    ->wrap()->tooltip(fn (CleaningScheduleChangeRequest $record): string => self::scheduleLabel($record->proposed_snapshot, false)),
                TextColumn::make('price_delta')->label(__('cleaning_catalog.materials.fields.price_delta'))->money(config('app.currency', 'SYP'))->sortable(),
                TextColumn::make('decision_summary')->label(__('cleaning_admin.support_workspace.decisions'))
                    ->state(fn (CleaningScheduleChangeRequest $record): string => ($record->decisions_count ?? 0) > 0
                        ? __('cleaning_admin.support_workspace.decision_counts', [
                            'accepted' => $record->accepted_count, 'pending' => $record->pending_count, 'rejected' => $record->rejected_count,
                        ]) : __('cleaning_admin.support_workspace.no_decisions'))->wrap(),
                TextColumn::make('created_at')->label(__('cleaning_catalog.materials.fields.created_at'))->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('cleaning_catalog.materials.fields.status'))
                    ->options([
                        'pending' => __('cleaning_catalog.materials.statuses.pending'),
                        'rejected' => __('cleaning_catalog.materials.statuses.rejected'),
                        'applied' => __('cleaning_catalog.materials.statuses.applied'),
                        'resolved' => __('cleaning_catalog.materials.statuses.resolved'),
                        'cancelled' => __('cleaning_catalog.materials.statuses.cancelled'),
                    ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningScheduleChangeRequests::route('/')];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['booking', 'customer'])->withCount([
            'decisions',
            'decisions as accepted_count' => fn (Builder $q) => $q->where('decision', 'accepted'),
            'decisions as pending_count' => fn (Builder $q) => $q->where('decision', 'pending'),
            'decisions as rejected_count' => fn (Builder $q) => $q->where('decision', 'rejected'),
        ]);
    }

    private static function scheduleLabel(?array $snapshot, bool $compact = true): string
    {
        $dates = collect($snapshot['sessions'] ?? [])
            ->filter(fn ($item): bool => is_array($item) && filled($item['date'] ?? null) && filled($item['time'] ?? null))
            ->map(fn (array $item): string => (string) $item['date'].' '.substr((string) $item['time'], 0, 5))
            ->values();

        if ($dates->isEmpty()) {
            return '—';
        }

        return $compact && $dates->count() > 2
            ? $dates->take(2)->implode(' · ').' · '.__('cleaning_admin.support_workspace.more_dates', ['count' => $dates->count() - 2])
            : $dates->implode(' · ');
    }

    public static function canViewAny(): bool
    {
        return self::allowed('cleaning_bookings.view');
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

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
