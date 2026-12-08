<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningEquipmentHandoverService;
use Modules\Cleaning\Services\CleaningMaterialInventoryService;
use Modules\Cleaning\Services\CleaningV3MaterialPreparation;

final class CleaningInventoryOperations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $cluster = CleaningMaterialsCluster::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;
    protected static ?int $navigationSort = 20;
    protected string $view = 'filament.cleaning-admin.pages.inventory-operations';

    #[Url]
    public string $status = 'attention';

    #[Url]
    public ?int $booking = null;

    #[Url]
    public ?int $asset = null;

    private const TERMINAL = ['completed', 'partially_completed', 'cancelled'];
    private const RETURN_REVIEW = ['return_pending_confirmation', 'failure_pending_confirmation'];

    public static function getNavigationLabel(): string
    {
        return __('cleaning_inventory_operations.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        return CleaningBookingResource::canViewAny();
    }

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();
        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (! array_key_exists($this->status, $this->statuses())) {
            $this->status = 'attention';
        }
    }

    public function statuses(): array
    {
        return collect(['attention', 'awaiting_receipt', 'in_use', 'awaiting_return', 'stock_issue', 'history', 'all'])
            ->mapWithKeys(fn ($status) => [$status => __('cleaning_inventory_operations.filters.'.$status)])->all();
    }

    public function selectStatus(string $status): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(array_key_exists($status, $this->statuses()), 422);
        $this->status = $status;
        $this->booking = null;
        $this->asset = null;
        $this->resetTable();
    }

    public static function queryFor(string $status): Builder
    {
        $query = CleaningBooking::query()->where('contract_version', 'v3')
            ->where(fn ($q) => $q->whereHas('materialKit')->orWhereHas('inventoryEquipmentReservations'));
        $stock = fn ($q) => $q->whereNotIn('status', self::TERMINAL)->whereHas('materialKit', fn ($kit) => $kit->where('status', 'preparing'));
        $returns = fn ($q) => $q->whereHas('inventoryEquipmentReservations', fn ($asset) => $asset->whereIn('status', self::RETURN_REVIEW))
            ->orWhere(fn ($q) => $q->whereIn('status', self::TERMINAL)->whereHas('inventoryEquipmentReservations',
                fn ($asset) => $asset->whereIn('status', ['handed_over', 'acknowledged'])));
        return match ($status) {
            'stock_issue' => $query->where($stock),
            'awaiting_return' => $query->where($returns),
            'awaiting_receipt' => $query->whereNotIn('status', self::TERMINAL)->where(fn ($q) => $q
                ->whereHas('materialKit', fn ($kit) => $kit->where('status', 'ready'))
                ->orWhereHas('inventoryEquipmentReservations', fn ($asset) => $asset->where('status', 'handed_over'))),
            'in_use' => $query->whereNotIn('status', self::TERMINAL)->where(fn ($q) => $q
                ->whereHas('materialKit', fn ($kit) => $kit->where('status', 'received'))
                ->orWhereHas('inventoryEquipmentReservations', fn ($asset) => $asset->where('status', 'acknowledged'))),
            'history' => $query->whereIn('status', self::TERMINAL),
            'all' => $query,
            default => $query->where(fn ($q) => $q->where($stock)->orWhere($returns)
                ->orWhere(fn ($q) => $q->whereNotIn('status', self::TERMINAL)
                    ->whereHas('inventoryEquipmentReservations', fn ($asset) => $asset->where('status', 'reserved')))
                ->orWhere(fn ($q) => $q->whereIn('status', self::TERMINAL)->whereHas('materialKit', fn ($kit) => $kit->where('status', 'received'))
                    ->whereHas('materials', fn ($line) => $line->where('inventory_status', 'reserved')))),
        };
    }

    private function bookingQuery(): Builder
    {
        abort_unless(static::canAccess(), 403);
        return self::queryFor($this->booking !== null || $this->asset !== null ? 'all' : $this->status)
            ->when($this->booking !== null, fn ($query) => $query->whereKey($this->booking))
            ->when($this->asset !== null, fn ($query) => $query->whereHas('inventoryEquipmentReservations',
                fn ($reservation) => $reservation->where('cleaning_special_service_equipment_id', $this->asset)))
            ->with(['materialKit.receivedByWorker.user', 'materialKit.receivedBySupervisor',
                'inventoryEquipmentReservations.equipment', 'inventoryEquipmentReservations.worker.user', 'inventoryEquipmentReservations.supervisor',
                'supervisorAssignments.supervisor', 'sessions.workerAssignments.worker.user'])
            ->withCount(['materials as material_types_count' => fn ($query) => $query->where('inventory_status', '!=', 'released')
                ->select(\Illuminate\Support\Facades\DB::raw('count(distinct cleaning_material_type_id)'))]);
    }

    private static function group(CleaningBooking $record): bool
    {
        return app(\Modules\Cleaning\Services\CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($record);
    }

    private static function recipient(CleaningBooking $record): string
    {
        $group = self::group($record);
        $name = $group
            ? $record->supervisorAssignments->first(fn ($assignment) => $assignment->released_at === null && (int) $assignment->active_slot === 1)?->supervisor?->name
            : $record->sessions->flatMap->workerAssignments
                ->filter(fn ($assignment) => $assignment->released_at === null
                    && in_array($assignment->status->value, \Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus::acceptedValues(), true))
                ->unique('worker_id')->when(fn ($assignments) => $assignments->count() === 1, fn ($assignments) => $assignments,
                    fn () => collect())->first()?->worker?->user?->name;
        return __('cleaning_inventory_operations.'.($group ? 'supervisor' : 'worker')).' · '.($name ?? __('cleaning_inventory_operations.waiting_assignment'));
    }

    private static function nextAction(CleaningBooking $record): string
    {
        $assets = $record->inventoryEquipmentReservations;
        if ($record->materialKit?->status === 'preparing' && ! in_array($record->status->value, self::TERMINAL, true)) {
            return __('cleaning_inventory_operations.stock_issue');
        }
        if ($assets->contains(fn ($asset) => in_array($asset->status, self::RETURN_REVIEW, true))) {
            return __('cleaning_inventory_operations.verify_return');
        }
        if ($assets->contains('status', 'reserved')) {
            return __('cleaning_inventory_operations.handover');
        }
        if ($record->materialKit?->status === 'ready' || $assets->contains('status', 'handed_over')) {
            return __('cleaning_inventory_operations.filters.awaiting_receipt');
        }
        if ($assets->contains('status', 'acknowledged')) {
            return __('cleaning_inventory_operations.filters.'.(in_array($record->status->value, self::TERMINAL, true) ? 'awaiting_return' : 'in_use'));
        }
        return __('cleaning_inventory_operations.no_action');
    }

    public function table(Table $table): Table
    {
        return $table->query(fn () => $this->bookingQuery())
            ->columns([
                TextColumn::make('booking_number')->label(__('cleaning_inventory_operations.booking'))
                    ->formatStateUsing(fn ($state) => CleaningBooking::displayNumber($state))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('booking_number', 'like', '%'.ltrim($search, '#').'%'))
                    ->url(fn (CleaningBooking $record) => CleaningBookingResource::canView($record)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record]) : null),
                TextColumn::make('scheduled_date')->label(__('cleaning_inventory_operations.visit'))->date()->sortable()
                    ->description(fn (CleaningBooking $record) => mb_substr((string) $record->scheduled_time, 0, 5)),
                TextColumn::make('recipient')->label(__('cleaning_inventory_operations.responsibility'))
                    ->state(fn (CleaningBooking $record) => self::recipient($record))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($q) => $q
                        ->whereHas('supervisorAssignments.supervisor', fn ($person) => $person->where('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('sessions.workerAssignments.worker.user', fn ($person) => $person->where('name', 'like', '%'.$search.'%')))),
                TextColumn::make('materials_summary')->label(__('cleaning_inventory_operations.materials'))
                    ->state(fn (CleaningBooking $record) => $record->materialKit === null ? '—'
                        : __('cleaning_inventory_operations.material_state.'.$record->materialKit->status).' · '.$record->material_types_count),
                TextColumn::make('assets_summary')->label(__('cleaning_inventory_operations.equipment'))
                    ->state(fn (CleaningBooking $record) => $record->inventoryEquipmentReservations->pluck('equipment.name')->filter()->implode('، ') ?: '—')
                    ->limit(50)->searchable(query: fn (Builder $query, string $search) => $query->whereHas('inventoryEquipmentReservations.equipment',
                        fn ($asset) => $asset->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('asset_code', 'like', '%'.$search.'%')))),
                TextColumn::make('next_action')->label(__('cleaning_inventory_operations.next_action'))
                    ->state(fn (CleaningBooking $record) => self::nextAction($record)),
            ])
            ->recordActions([
                Action::make('details')->label(__('cleaning_inventory_operations.details'))
                    ->modalHeading(fn (CleaningBooking $record) => CleaningBooking::displayNumber($record->booking_number))
                    ->modalContent(function (CleaningBooking $record) {
                        abort_unless(static::canAccess() && CleaningBookingResource::canView($record), 403);
                        $requirements = null;
                        try {
                            $requirements = app(CleaningV3MaterialPreparation::class)->projection($record);
                        } catch (\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                            // Display a real reconciliation exception, not false readiness.
                        }
                        return view('filament.cleaning-admin.pages.inventory-operation-detail', ['record' => $record, 'requirements' => $requirements]);
                    })->modalSubmitAction(false)->modalCancelActionLabel(__('cleaning_inventory_operations.close')),
                Action::make('retry_stock')->label(__('cleaning_inventory_operations.retry_stock'))
                    ->visible(fn (CleaningBooking $record) => self::allowed('cleaning_bookings.update')
                        && $record->materialKit?->status === 'preparing' && ! in_array($record->status->value, self::TERMINAL, true))
                    ->requiresConfirmation()->action(function (CleaningBooking $record): void {
                        abort_unless(self::allowed('cleaning_bookings.update'), 403);
                        $result = app(CleaningV3MaterialPreparation::class)->allocate($record);
                        Notification::make()->title(__('cleaning_inventory_operations.'.($result === 'shortage' ? 'stock_issue' : 'allocated')))
                            ->color($result === 'shortage' ? 'warning' : 'success')->send();
                    }),
                Action::make('handover')->label(__('cleaning_inventory_operations.handover'))
                    ->visible(fn (CleaningBooking $record) => self::allowed('bookings.update') && $record->inventoryEquipmentReservations->contains('status', 'reserved'))
                    ->form([
                        Select::make('reservationId')->label(__('cleaning_inventory_operations.equipment'))->required()
                            ->options(fn (CleaningBooking $record) => self::assetOptions($record, ['reserved'])),
                        Textarea::make('note')->label(__('cleaning_inventory_operations.note'))->maxLength(2000),
                    ])->action(function (CleaningBooking $record, array $data): void {
                        abort_unless(self::allowed('bookings.update'), 403);
                        $asset = $record->inventoryEquipmentReservations()->whereKey($data['reservationId'])->firstOrFail();
                        app(CleaningEquipmentHandoverService::class)->handover($asset, auth()->user(), (string) ($data['note'] ?? ''));
                        Notification::make()->title(__('cleaning_inventory_operations.saved'))->success()->send();
                    }),
                Action::make('verify_return')->label(__('cleaning_inventory_operations.verify_return'))
                    ->visible(fn (CleaningBooking $record) => self::allowed('bookings.update')
                        && $record->inventoryEquipmentReservations->contains(fn ($asset) => in_array($asset->status, self::RETURN_REVIEW, true)))
                    ->form([
                        Select::make('reservationId')->label(__('cleaning_inventory_operations.equipment'))->required()
                            ->options(fn (CleaningBooking $record) => self::assetOptions($record, self::RETURN_REVIEW)),
                        Textarea::make('note')->label(__('cleaning_inventory_operations.note'))->required()->maxLength(2000),
                    ])->action(function (CleaningBooking $record, array $data): void {
                        abort_unless(self::allowed('bookings.update'), 403);
                        $asset = $record->inventoryEquipmentReservations()->whereKey($data['reservationId'])->firstOrFail();
                        app(CleaningEquipmentHandoverService::class)->confirmReturn($asset, auth()->user(), $data['note']);
                        Notification::make()->title(__('cleaning_inventory_operations.saved'))->success()->send();
                    }),
                Action::make('confirm_loss')->label(__('cleaning_inventory_operations.confirm_loss'))->color('danger')
                    ->visible(fn (CleaningBooking $record) => self::allowed('bookings.update')
                        && $record->inventoryEquipmentReservations->contains(fn ($asset) => in_array($asset->status,
                            ['handed_over', 'acknowledged', ...self::RETURN_REVIEW], true)))
                    ->form([
                        Select::make('reservationId')->label(__('cleaning_inventory_operations.equipment'))->required()
                            ->options(fn (CleaningBooking $record) => self::assetOptions($record, ['handed_over', 'acknowledged', ...self::RETURN_REVIEW])),
                        Textarea::make('note')->label(__('cleaning_inventory_operations.note'))->required()->maxLength(2000),
                    ])->requiresConfirmation()->action(function (CleaningBooking $record, array $data): void {
                        abort_unless(self::allowed('bookings.update'), 403);
                        $asset = $record->inventoryEquipmentReservations()->whereKey($data['reservationId'])->firstOrFail();
                        app(CleaningEquipmentHandoverService::class)->confirmReturn($asset, auth()->user(), $data['note'], 'lost');
                        Notification::make()->title(__('cleaning_inventory_operations.saved'))->success()->send();
                    }),
                Action::make('reconcile')->label(__('cleaning_inventory_operations.reconcile'))
                    ->visible(fn (CleaningBooking $record) => self::allowed('cleaning_bookings.update')
                        && $record->materialKit?->status === 'received' && in_array($record->status->value, self::TERMINAL, true)
                        && $record->materials()->whereIn('inventory_status', ['reserved', 'consumed'])->exists())
                    ->form([
                        Select::make('lineId')->label(__('cleaning_inventory_operations.materials'))->required()
                            ->options(fn (CleaningBooking $record) => $record->materials()->whereIn('inventory_status', ['reserved', 'consumed'])
                                ->with('material', 'unit')->get()->mapWithKeys(fn ($line) => [$line->id => $line->material?->name.' · '.$line->quantity.' '.$line->unit?->symbol])->all()),
                        ...array_map(fn ($field) => TextInput::make($field)->label(__('cleaning_inventory_operations.'.$field))->numeric()->minValue(0)->required(),
                            ['used', 'returned', 'damaged', 'lost']),
                        Textarea::make('note')->label(__('cleaning_inventory_operations.note'))->required()->maxLength(2000),
                    ])->action(function (CleaningBooking $record, array $data): void {
                        abort_unless(self::allowed('cleaning_bookings.update'), 403);
                        $line = $record->materials()->whereKey($data['lineId'])->firstOrFail();
                        app(CleaningMaterialInventoryService::class)->reconcileUsage($line, auth()->user(), $data, $data['note']);
                        Notification::make()->title(__('cleaning_inventory_operations.saved'))->success()->send();
                    }),
            ])->defaultSort('scheduled_date', 'asc')->paginated([15, 30, 50]);
    }

    private static function assetOptions(CleaningBooking $record, array $statuses): array
    {
        return $record->inventoryEquipmentReservations->filter(fn ($asset) => in_array($asset->status, $statuses, true))
            ->mapWithKeys(fn ($asset) => [$asset->id => $asset->equipment?->name.' · '.$asset->equipment?->asset_code])->all();
    }
}
