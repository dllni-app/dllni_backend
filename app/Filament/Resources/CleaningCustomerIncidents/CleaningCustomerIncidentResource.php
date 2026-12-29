<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningCustomerIncidents;

use App\Filament\Clusters\CleaningOperationsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningCustomerIncidents\Pages\ListCleaningCustomerIncidents;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningCustomerIncident;
use Modules\Cleaning\Services\CleaningCustomerIncidentService;

final class CleaningCustomerIncidentResource extends Resource
{
    protected static ?string $model = CleaningCustomerIncident::class;
    protected static ?string $cluster = CleaningOperationsCluster::class;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';
    protected static ?int $navigationSort = 10;

    public static function getNavigationLabel(): string { return 'بلاغات العملاء'; }
    public static function getModelLabel(): string { return 'بلاغ عميل'; }
    public static function getPluralModelLabel(): string { return 'بلاغات العملاء'; }
    public static function canAccess(): bool { return static::canViewAny(); }
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'Super Admin']) ?? false;
    }
    public static function canCreate(): bool { return false; }
    public static function canEdit(Model $record): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['booking', 'customer', 'reporter']);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('booking.booking_number')->label(__('cleaning_admin.support_workspace.booking'))
                ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state))
                ->url(fn (CleaningCustomerIncident $record): ?string => $record->booking && CleaningBookingResource::canView($record->booking)
                    ? CleaningBookingResource::getUrl('view', ['record' => $record->booking]) : null)
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('booking', fn (Builder $booking) => $booking->where('booking_number', 'like', '%'.ltrim($search, '#').'%')))
                ->sortable()->placeholder('—'),
            TextColumn::make('customer.name')->label(__('cleaning_admin.support_workspace.customer'))->searchable()
                ->description(fn (CleaningCustomerIncident $record): string => $record->customer?->phone ?: 'لا يوجد هاتف')->placeholder('—'),
            TextColumn::make('reporter.name')->label(__('cleaning_admin.support_workspace.reporter'))->searchable()
                ->description(fn (CleaningCustomerIncident $record): string => self::roleLabel($record->reporter_role).' — '.($record->reporter?->phone ?: 'لا يوجد هاتف'))->placeholder('—'),
            TextColumn::make('categories')->label(__('cleaning_admin.support_workspace.categories'))
                ->formatStateUsing(fn (string $state): string => self::categoryLabel($state))->badge()->wrap(),
            TextColumn::make('description')->label(__('cleaning_admin.support_workspace.description'))->limit(100)->wrap()
                ->tooltip(fn (CleaningCustomerIncident $record): string => $record->description),
            TextColumn::make('created_at')->label(__('cleaning_admin.support_workspace.reported_at'))->dateTime('Y-m-d H:i')->sortable(),
        ])->filters([
            SelectFilter::make('reporter_role')->label(__('cleaning_admin.support_workspace.reporter_role'))
                ->options(['worker' => self::roleLabel('worker'), 'supervisor' => self::roleLabel('supervisor')]),
            SelectFilter::make('category')->label(__('cleaning_admin.support_workspace.categories'))
                ->options(collect(array_keys(CleaningCustomerIncidentService::CATEGORIES))->mapWithKeys(fn (string $key): array => [$key => self::categoryLabel($key)])->all())
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                    ? $query->whereJsonContains('categories', $data['value']) : $query),
        ])->defaultSort('created_at', 'desc');
    }

    public static function roleLabel(?string $role): string
    {
        return $role !== null && in_array($role, ['worker', 'supervisor'], true)
            ? __('cleaning_admin.support_workspace.'.$role)
            : '—';
    }

    public static function categoryLabel(string $category): string
    {
        return trans()->has('cleaning_admin.support_workspace.incident_categories.'.$category)
            ? __('cleaning_admin.support_workspace.incident_categories.'.$category)
            : (CleaningCustomerIncidentService::CATEGORIES[$category] ?? $category);
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningCustomerIncidents::route('/')];
    }
}
