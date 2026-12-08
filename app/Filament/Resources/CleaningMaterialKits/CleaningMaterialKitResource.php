<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningMaterialKits;

use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningMaterialKits\Pages\EditCleaningMaterialKit;
use App\Filament\Resources\CleaningMaterialKits\Pages\ListCleaningMaterialKits;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingMaterial;
use Modules\Cleaning\Models\CleaningBookingMaterialKit;
use Modules\Cleaning\Services\CleaningGroupCustodyPolicy;
use Modules\Cleaning\Services\CleaningMaterialInventoryService;
use Modules\Cleaning\Services\CleaningV3MaterialPreparation;

final class CleaningMaterialKitResource extends Resource
{
    protected static ?string $model = CleaningBookingMaterialKit::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $cluster = CleaningMaterialsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 20;

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.workspace.preparation');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singulars.material_kit');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.kits');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('status')
                ->label(__('cleaning_catalog.materials.fields.status'))
                ->required()
                ->options(fn (?CleaningBookingMaterialKit $record): array => [
                    'preparing' => __('cleaning_catalog.materials.statuses.preparing'),
                    'ready' => __('cleaning_catalog.materials.statuses.ready'),
                    ...($record?->status === CleaningBookingMaterialKit::RECEIVED
                        ? ['received' => __('cleaning_catalog.materials.statuses.received')]
                        : []),
                ])->disabled(fn (?CleaningBookingMaterialKit $record): bool => $record?->status === CleaningBookingMaterialKit::RECEIVED)
                ->visible(fn (?CleaningBookingMaterialKit $record): bool => $record?->booking?->contract_version !== 'v3'),
            DateTimePicker::make('prepared_at')->label(__('cleaning_catalog.materials.fields.prepared_at'))
                ->disabled()->dehydrated(false),
            Textarea::make('notes')->label(__('cleaning_catalog.materials.fields.notes'))->maxLength(2000)->columnSpanFull()
                ->visible(fn (?CleaningBookingMaterialKit $record): bool => $record?->booking?->contract_version !== 'v3'),
            Placeholder::make('preparation_requirements')->label('مواد الطلب')
                ->visible(fn (?CleaningBookingMaterialKit $record): bool => $record?->booking?->contract_version === 'v3')
                ->content(function (CleaningBookingMaterialKit $record): \Illuminate\Support\HtmlString {
                    try {
                        $projection = app(CleaningV3MaterialPreparation::class)->projection($record->booking);
                    } catch (\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                        return new \Illuminate\Support\HtmlString('تعذّر التحقق من متطلبات المواد.');
                    }
                    $status = e(__('cleaning_catalog.materials.statuses.'.$record->status));
                    $lines = collect($projection['lines'])->map(fn (array $line): string =>
                        '<tr><td>'.e($line['name']).'</td><td>'.e($line['required'].' '.$line['unit']).'</td><td>'.e($line['allocated']).'</td><td>'.e($line['available']).'</td><td>'.e($line['missing']).'</td></tr>')->implode('');
                    return new \Illuminate\Support\HtmlString('<p>'.$status.'</p><div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th>المادة</th><th>المطلوب</th><th>المخصص</th><th>المتاح</th><th>الناقص</th></tr></thead><tbody>'.$lines.'</tbody></table></div>');
                })->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('booking.booking_number')->label(__('cleaning_catalog.materials.fields.booking'))
                    ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state))
                    ->url(fn (CleaningBookingMaterialKit $record): ?string => $record->booking && CleaningBookingResource::canView($record->booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record->booking]) : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('booking', fn (Builder $b) => $b->where('booking_number', 'like', '%'.ltrim($search, '#').'%')))->sortable(),
                TextColumn::make('booking.scheduled_date')->label(__('cleaning_catalog.materials.workspace.booking_date'))->date()->sortable(),
                TextColumn::make('status')->label(__('cleaning_catalog.materials.fields.status'))->badge()
                    ->color(fn (string $state): string => match ($state) {
                        CleaningBookingMaterialKit::PREPARING => 'warning',
                        CleaningBookingMaterialKit::READY => 'info',
                        CleaningBookingMaterialKit::RECEIVED => 'success',
                        default => 'gray',
                    })->formatStateUsing(fn (string $state): string => __('cleaning_catalog.materials.statuses.'.$state))->sortable(),
                TextColumn::make('prepared_at')->label(__('cleaning_catalog.materials.fields.prepared_at'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('custodian')->label(__('cleaning_catalog.materials.fields.received_by'))
                    ->state(fn (CleaningBookingMaterialKit $record): ?string => $record->receivedBySupervisor?->name ?? $record->receivedByWorker?->user?->name)
                    ->description(fn (CleaningBookingMaterialKit $record): ?string => $record->received_by_supervisor_user_id !== null
                        ? __('cleaning_admin.support_workspace.supervisor') : ($record->received_by_worker_id !== null ? __('cleaning_admin.support_workspace.worker') : null))
                    ->placeholder('—'),
                TextColumn::make('received_at')->label(__('cleaning_catalog.materials.fields.received_at'))->dateTime()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('cleaning_catalog.materials.fields.status'))
                    ->options([
                        'preparing' => __('cleaning_catalog.materials.statuses.preparing'),
                        'ready' => __('cleaning_catalog.materials.statuses.ready'),
                        'received' => __('cleaning_catalog.materials.statuses.received'),
                    ]),
            ])
            ->recordActions([
                EditAction::make()->label(fn (CleaningBookingMaterialKit $record): string => $record->booking?->contract_version === 'v3'
                    ? __($record->status === CleaningBookingMaterialKit::PREPARING
                        ? 'cleaning_catalog.materials.workspace.review_preparation'
                        : 'cleaning_catalog.materials.workspace.material_details')
                    : __('filament-actions::edit.single.label')),
                Action::make('receive_by_supervisor')
                    ->label('تسليم عهدة المواد للمشرف')
                    ->icon('heroicon-o-user-group')
                    ->visible(fn (CleaningBookingMaterialKit $record): bool => self::allowed('cleaning_bookings.update')
                        && $record->status === CleaningBookingMaterialKit::READY
                        && $record->booking !== null
                        && app(CleaningGroupCustodyPolicy::class)->usesSupervisorMaterialCustody($record->booking)
                        && $record->booking->supervisorAssignments()->whereNull('released_at')->exists()
                        && ! in_array($record->booking->status->value, ['cancelled', 'completed', 'partially_completed'], true))
                    ->form([Textarea::make('note')->label('محضر التسليم')->required()->maxLength(2000)])
                    ->action(function (CleaningBookingMaterialKit $record, array $data): void {
                        $supervisor = $record->booking->supervisorAssignments()->whereNull('released_at')->firstOrFail()->supervisor;
                        app(CleaningMaterialInventoryService::class)->receiveKitForSupervisor($record->booking, $supervisor, auth()->user(), $data['note']);
                        Notification::make()->title('تم تسجيل استلام المشرف للمواد')->success()->send();
                    }),
                Action::make('reconcile_usage')
                    ->label('تسوية استخدام المواد')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->visible(fn (CleaningBookingMaterialKit $record): bool => self::allowed('cleaning_bookings.update')
                        && $record->status === CleaningBookingMaterialKit::RECEIVED
                        && $record->booking !== null
                        && app(CleaningMaterialInventoryService::class)->canReconcileUsage($record->booking)
                        && $record->booking?->materials()->whereIn('inventory_status', ['reserved', 'consumed'])->exists())
                    ->form([
                        Repeater::make('lines')->label('الكميات المصروفة والمستخدمة')
                            ->schema([
                                Hidden::make('id')->required(),
                                TextInput::make('material')->label('المادة')->disabled()->dehydrated(false),
                                TextInput::make('used')->label('المستخدم')->numeric()->minValue(0)->required(),
                                TextInput::make('returned')->label('المعاد سليماً')->numeric()->minValue(0)->required(),
                                TextInput::make('damaged')->label('التالف')->numeric()->minValue(0)->required(),
                                TextInput::make('lost')->label('المفقود')->numeric()->minValue(0)->required(),
                            ])->columns(5)->addable(false)->deletable(false)->reorderable(false),
                        Textarea::make('note')->label('محضر التسوية')->required()->maxLength(2000),
                    ])
                    ->fillForm(fn (CleaningBookingMaterialKit $record): array => [
                        'lines' => $record->booking->materials()->with('material')->whereIn('inventory_status', ['reserved', 'consumed'])->get()
                            ->map(fn (CleaningBookingMaterial $line): array => [
                                'id' => $line->id, 'material' => $line->material?->name.' ('.$line->quantity.')',
                                'used' => $line->quantity, 'returned' => 0, 'damaged' => 0, 'lost' => 0,
                            ])->all(),
                    ])
                    ->action(function (CleaningBookingMaterialKit $record, array $data): void {
                        \Illuminate\Support\Facades\DB::transaction(function () use ($record, $data): void {
                            $booking = CleaningBooking::query()->whereKey($record->cleaning_booking_id)->lockForUpdate()->firstOrFail();
                            $booking->materialKit()->lockForUpdate()->firstOrFail();
                            $expectedIds = $record->booking->materials()->whereIn('inventory_status', ['reserved', 'consumed'])
                                ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id): int => (int) $id)->all();
                            $submitted = collect($data['lines'] ?? [])->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
                            if ($submitted !== collect($expectedIds)->sort()->values()->all()) {
                                throw \Illuminate\Validation\ValidationException::withMessages(['lines' => 'Material lines changed; reopen the reconciliation form.']);
                            }
                            foreach ($data['lines'] as $line) {
                                app(CleaningMaterialInventoryService::class)->reconcileUsage(
                                    CleaningBookingMaterial::query()->findOrFail($line['id']), auth()->user(),
                                    ['used' => $line['used'], 'returned' => $line['returned'], 'damaged' => $line['damaged'], 'lost' => $line['lost']],
                                    $data['note'],
                                );
                            }
                        });
                        Notification::make()->title('تمت تسوية المواد وتحديث المخزون')->success()->send();
                    }),
            ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningMaterialKits::route('/'), 'edit' => EditCleaningMaterialKit::route('/{record}/edit')];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereDoesntHave('booking', fn (Builder $query) => $query->where('contract_version', 'v3'))
            ->with(['booking', 'receivedByWorker.user', 'receivedBySupervisor']);
    }

    public static function canViewAny(): bool
    {
        return self::allowed('cleaning_bookings.view');
    }

    public static function canEdit(Model $record): bool
    {
        return self::allowed('cleaning_bookings.update');
    }

    public static function canCreate(): bool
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
