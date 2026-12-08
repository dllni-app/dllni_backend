<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningEquipmentReservations;

use App\Filament\Clusters\CleaningMaterialsCluster;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningEquipmentReservations\Pages\ListCleaningEquipmentReservations;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningEquipmentReservation;
use Modules\Cleaning\Services\CleaningEquipmentHandoverService;

final class CleaningEquipmentReservationResource extends Resource
{
    protected static ?string $model = CleaningEquipmentReservation::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $cluster = CleaningMaterialsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 21;

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_catalog.materials.workspace.custody');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_catalog.materials.singulars.equipment_reservation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_catalog.materials.equipment_reservations');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('equipment.name')->label(__('cleaning_catalog.materials.fields.equipment'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('equipment', fn (Builder $asset) => $asset
                        ->where(fn (Builder $match) => $match->where('name', 'like', '%'.$search.'%')->orWhere('asset_code', 'like', '%'.$search.'%'))))
                    ->description(fn (CleaningEquipmentReservation $record): ?string => $record->equipment?->asset_code),
                TextColumn::make('booking_number')->label(__('cleaning_catalog.materials.fields.booking'))
                    ->state(fn (CleaningEquipmentReservation $record): ?string => self::booking($record)?->booking_number)
                    ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state))
                    ->url(fn (CleaningEquipmentReservation $record): ?string => ($booking = self::booking($record)) && CleaningBookingResource::canView($booking)
                        ? CleaningBookingResource::getUrl('view', ['record' => $booking]) : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q
                        ->whereHas('booking', fn (Builder $b) => $b->where('booking_number', 'like', '%'.ltrim($search, '#').'%'))
                        ->orWhere(fn (Builder $legacy) => $legacy->whereNull('cleaning_booking_id')
                            ->whereHas('bookingSpecialService.booking', fn (Builder $b) => $b->where('booking_number', 'like', '%'.ltrim($search, '#').'%')))))
                    ->placeholder('—'),
                TextColumn::make('custodian')->label(__('cleaning_catalog.materials.fields.custodian'))
                    ->state(fn (CleaningEquipmentReservation $record): ?string => $record->supervisor?->name ?? $record->worker?->user?->name)
                    ->description(fn (CleaningEquipmentReservation $record): ?string => $record->supervisor_user_id !== null
                        ? __('cleaning_admin.support_workspace.supervisor') : ($record->worker_id !== null ? __('cleaning_admin.support_workspace.worker') : null))
                    ->placeholder('—'),
                TextColumn::make('reserved_from')->label('بداية الحجز')->dateTime()->sortable(),
                TextColumn::make('reserved_until')->label('نهاية الحجز')->dateTime()->sortable(),
                TextColumn::make('status')->label('حالة التسليم')->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'reserved', 'return_pending_confirmation' => 'warning',
                        'handed_over', 'acknowledged' => 'info',
                        'returned' => 'success',
                        'failure_pending_confirmation', 'failed', 'lost' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'reserved' => 'محجوزة',
                        'handed_over' => 'سُلّمت للعامل',
                        'acknowledged' => 'استلمها العامل',
                        'return_pending_confirmation' => 'بانتظار اعتماد الإرجاع',
                        'failure_pending_confirmation' => 'إرجاع مع عطل — بانتظار اعتماد',
                        'returned' => 'تم تأكيد الإرجاع',
                        'failed' => 'عطل مؤكد',
                        'lost' => 'معدات مفقودة',
                        'released' => 'أُلغي الحجز',
                        default => $state,
                    })->sortable(),
                TextColumn::make('handed_over_at')->label('وقت التسليم')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('acknowledged_at')->label('إقرار الاستلام')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('returned_at')->label('بلاغ الإرجاع')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('return_confirmed_at')->label('تأكيد الإدارة')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('failure_reason')->label('ملاحظات العطل')->limit(40)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('return_resolution')->label('نتيجة الإرجاع')->badge()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('cleaning_special_service_equipment_id')
                    ->label(__('cleaning_catalog.materials.fields.equipment'))->relationship('equipment', 'name')->searchable()->preload(),
                SelectFilter::make('return_review')->label(__('cleaning_catalog.materials.fields.return_review'))
                    ->options(['pending' => __('cleaning_catalog.materials.fields.awaiting_return_review')])
                    ->query(fn (Builder $query, array $data): Builder => ($data['value'] ?? null) === 'pending'
                        ? $query->whereIn('status', ['return_pending_confirmation', 'failure_pending_confirmation']) : $query),
                SelectFilter::make('status')->label('الحالة')->options([
                    'reserved' => 'محجوزة',
                    'handed_over' => 'سُلّمت',
                    'acknowledged' => 'مستلمة',
                    'return_pending_confirmation' => 'بانتظار تأكيد الإرجاع',
                    'failure_pending_confirmation' => 'بلاغ عطل بانتظار التأكيد',
                    'returned' => 'تم تأكيد الإرجاع',
                    'failed' => 'عطل مؤكد',
                    'lost' => 'مفقودة',
                    'released' => 'أُلغي الحجز',
                ]),
            ])
            ->recordActions([
                Action::make('report_supervisor_return')
                    ->label('استلام المعدة من المشرف')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('warning')
                    ->visible(fn (CleaningEquipmentReservation $record): bool => self::canOperate() && $record->supervisor_user_id !== null && in_array($record->status, ['handed_over', 'acknowledged'], true))
                    ->form([
                        Select::make('condition')->label('حالة المعدة')->options(['good' => 'سليمة', 'damaged' => 'تالفة'])->required(),
                        Textarea::make('note')->label('نتيجة الفحص عند الاستلام')->required()->maxLength(2000),
                    ])
                    ->action(function (CleaningEquipmentReservation $record, array $data): void {
                        app(CleaningEquipmentHandoverService::class)->reportGroupReturn($record, auth()->user(), $data['condition'] === 'damaged', $data['note']);
                        Notification::make()->title('تم تسجيل الاستلام، يرجى اعتماد النتيجة')->success()->send();
                    }),
                Action::make('handover')
                    ->label('تسليم المعدة')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('info')
                    ->visible(fn (CleaningEquipmentReservation $record): bool => self::canOperate() && $record->status === 'reserved')
                    ->requiresConfirmation()
                    ->modalHeading('تأكيد تسليم المعدة للعامل')
                    ->form([
                        Select::make('recipientWorkerId')->label('العامل المستلم')
                            ->options(fn (CleaningEquipmentReservation $record): array => $record->session?->workerAssignments()
                                ->whereNull('released_at')
                                ->whereIn('status', \Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus::acceptedValues())
                                ->with('worker.user')->get()->mapWithKeys(fn ($assignment): array => [
                                    (int) $assignment->worker_id => $assignment->worker?->user?->name ?? (string) $assignment->worker_id,
                                ])->all() ?? [])
                            ->visible(fn (CleaningEquipmentReservation $record): bool => $record->booking?->contract_version === 'v3'
                                && $record->session?->supervision_mode === 'worker')
                            ->required(fn (CleaningEquipmentReservation $record): bool => $record->booking?->contract_version === 'v3'
                                && $record->session?->supervision_mode === 'worker'),
                        Textarea::make('note')->label('ملاحظات التسليم')->maxLength(2000),
                    ])
                    ->action(function (CleaningEquipmentReservation $record, array $data): void {
                        app(CleaningEquipmentHandoverService::class)->handover($record, auth()->user(), (string) ($data['note'] ?? ''),
                            isset($data['recipientWorkerId']) ? (int) $data['recipientWorkerId'] : null);
                        Notification::make()->title('تم تسجيل تسليم المعدة')->success()->send();
                    }),
                Action::make('confirm_return')
                    ->label('اعتماد الإرجاع')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (CleaningEquipmentReservation $record): bool => self::canOperate() && in_array(
                        $record->status, ['return_pending_confirmation', 'failure_pending_confirmation'], true
                    ))
                    ->requiresConfirmation()
                    ->modalHeading('فحص المعدة وتأكيد استلامها')
                    ->modalDescription('لن تصبح المعدة متاحة إلا بعد اعتماد الإرجاع. المعدة المبلّغ عن عطلها ستُحوّل للصيانة.')
                    ->form([Textarea::make('note')->label('نتيجة الفحص وملاحظات الإدارة')->required()->maxLength(2000)])
                    ->action(function (CleaningEquipmentReservation $record, array $data): void {
                        app(CleaningEquipmentHandoverService::class)->confirmReturn($record, auth()->user(), (string) $data['note']);
                        Notification::make()->title('تم اعتماد الإرجاع وتحديث حالة المعدة')->success()->send();
                    }),
                Action::make('declare_lost')
                    ->label('تسجيل فقدان المعدة')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('danger')
                    ->visible(fn (CleaningEquipmentReservation $record): bool => self::canOperate() && in_array($record->status, [
                        'handed_over', 'acknowledged', 'return_pending_confirmation', 'failure_pending_confirmation',
                    ], true))
                    ->requiresConfirmation()
                    ->form([Textarea::make('note')->label('سبب الفقد ومحضر الإدارة')->required()->maxLength(2000)])
                    ->action(function (CleaningEquipmentReservation $record, array $data): void {
                        app(CleaningEquipmentHandoverService::class)->confirmReturn($record, auth()->user(), $data['note'], 'lost');
                        Notification::make()->title('تم إثبات الفقد وإخراج المعدة من المتاح')->success()->send();
                    }),
            ])
            ->defaultSort('reserved_from', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListCleaningEquipmentReservations::route('/')];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNull('payment_quote_id')
            ->whereDoesntHave('booking', fn (Builder $query) => $query->where('contract_version', 'v3'))
            ->with(['booking', 'bookingSpecialService.booking', 'equipment', 'worker.user', 'supervisor']);
    }

    private static function booking(CleaningEquipmentReservation $record): ?CleaningBooking
    {
        return $record->booking ?? $record->bookingSpecialService?->booking;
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

    private static function canOperate(): bool
    {
        return self::allowed('bookings.update');
    }

    private static function allowed(string $permission): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasAnyRole(['admin', 'Super Admin']) || $user->can($permission));
    }
}
