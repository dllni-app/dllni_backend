<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings;

use App\Enums\DisputeStatus;
use App\Enums\SupportCaseKind;
use App\Enums\SupportCaseStatus;
use App\Filament\Clusters\CleaningOperationsCluster;
use App\Filament\Resources\CleaningBookings\Pages\EditCleaningBooking;
use App\Filament\Resources\CleaningBookings\Pages\ListCleaningBookings;
use App\Filament\Resources\CleaningBookings\Pages\ViewCleaningBooking;
use App\Filament\Resources\CleaningBookings\Schemas\CleaningBookingForm;
use App\Filament\Resources\CleaningBookings\Schemas\CleaningBookingInfolist;
use App\Filament\Resources\CleaningBookings\Tables\CleaningBookingsTable;
use App\Models\SupportCase;
use App\Models\User;
use BackedEnum;
use Carbon\Carbon;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Models\CleaningBookingWorkerLocationPoint;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Services\CleaningBookingTeamPresentation;
use Throwable;

final class CleaningBookingResource extends Resource
{
    protected static ?string $model = CleaningBooking::class;

    protected static ?string $cluster = CleaningOperationsCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::cleaning();
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_admin.cleaning_bookings.nav_label');
    }

    public static function getNavigationTooltip(): ?string
    {
        return __('cleaning_admin.cleaning_bookings.tooltip');
    }

    public static function getModelLabel(): string
    {
        return __('cleaning_admin.cleaning_bookings.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cleaning_admin.cleaning_bookings.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return CleaningBookingForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return self::detailSchema($schema);
    }

    public static function detailSchema(Schema $schema, array $additional = []): Schema
    {
        $sections = CleaningBookingInfolist::sections();
        $sections['execution'][] =
            Section::make('الخريطة ومسار العاملين')
                ->description('يعرض آخر موقع محفوظ لكل عامل والمسار الفعلي المسجل أثناء توجهه إلى موقع الحجز.')
                ->schema([
                    ViewEntry::make('worker_tracking')
                        ->hiddenLabel()
                        ->getStateUsing(fn (CleaningBooking $record): array => self::workerTrackingState($record))
                        ->view('filament.resources.cleaning-bookings.infolists.worker-tracking')
                        ->columnSpanFull(),
                ])
                ->columnSpanFull();
        foreach ($additional as $key => $components) {
            $sections[$key] = [...$sections[$key], ...$components];
        }

        return $schema->columns(1)->components([
            \Filament\Schemas\Components\Tabs::make(__('cleaning_admin.booking_workspace.detail_summary'))
                ->tabs([
                    \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.booking_workspace.detail_summary'))->schema($sections['summary']),
                    \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.booking_workspace.detail_execution'))->schema($sections['execution']),
                    \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.booking_workspace.detail_finance'))->schema($sections['finance']),
                    \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.booking_workspace.detail_exceptions'))->schema($sections['exceptions']),
                ])
                ->extraAttributes(['class' => 'cleaning-booking-task-tabs'])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return CleaningBookingsTable::configure($table)
            ->pushFilters([
                SelectFilter::make('customer')
                    ->label('العميل')
                    ->relationship(
                        name: 'customer',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->whereHas('cleaningBookings')
                            ->orderBy('name'),
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (User $record): string => sprintf('%s (%s)', $record->name, $record->phone ?: '-'),
                    )
                    ->searchable(['name', 'phone']),
            ])
            ->pushColumns([
                TextColumn::make('open_dispute_status')
                    ->label(__('cleaning_admin.booking_workspace.open_dispute'))
                    ->getStateUsing(function (CleaningBooking $record): ?string {
                        $count = (int) ($record->open_disputes_count ?? 0)
                            + (int) ($record->open_support_cases_count ?? 0);

                        return $count > 0 ? 'open' : null;
                    })
                    ->badge()
                    ->formatStateUsing(fn (): string => __('cleaning_admin.booking_workspace.dispute_exists'))
                    ->color('danger')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->placeholder('—'),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'customer',
                'worker.user',
                'preferredWorker.user',
                'rooms',
                'workerAssignments.worker.user',
                'acceptedWorkerAssignments.worker.user',
            ])
            ->withCount([
                'disputes as open_disputes_count' => fn (Builder $query): Builder => $query->whereIn('status', [
                    DisputeStatus::Open->value,
                    DisputeStatus::UnderReview->value,
                ]),
            ])
            ->addSelect([
                'open_support_cases_count' => SupportCase::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('support_cases.booking_id', 'cleaning_bookings.id')
                    ->where('support_cases.booking_type', CleaningBooking::class)
                    ->where('support_cases.kind', SupportCaseKind::Complaint->value)
                    ->whereIn('support_cases.status', SupportCaseStatus::activeValues()),
            ]);
    }

    public static function canViewAny(): bool
    {
        return self::hasPermission('bookings.view');
    }

    public static function canView(Model $record): bool
    {
        return self::hasPermission('bookings.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return self::hasPermission('bookings.update')
            && $record instanceof CleaningBooking
            && $record->contract_version !== 'v3'
            && $record->status !== CleaningBookingStatus::PartiallyCompleted;
    }

    public static function canDelete(Model $record): bool
    {
        return self::hasPermission('bookings.delete')
            && (! $record instanceof CleaningBooking || ($record->contract_version !== 'v3' && $record->status !== CleaningBookingStatus::PartiallyCompleted));
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCleaningBookings::route('/'),
            'view' => ViewCleaningBooking::route('/{record}'),
            'edit' => EditCleaningBooking::route('/{record}/edit'),
        ];
    }

    /**
     * @return array{
     *     bookingStatusLabel:string,
     *     requiredWorkers:int,
     *     acceptedWorkers:int,
     *     activelyTrackedWorkers:int,
     *     workers:array<int, array<string, mixed>>
     * }
     */
    private static function workerTrackingState(CleaningBooking $record): array
    {
        $relations = [
            'worker.user',
            'acceptedWorkerAssignments.worker.user',
        ];

        if (DatabaseSchema::hasTable('cleaning_booking_worker_location_points')) {
            $relations[] = 'acceptedWorkerAssignments.locationPoints';
        }

        $record->loadMissing($relations);

        $workers = $record->acceptedWorkerAssignments
            ->map(fn (CleaningBookingWorkerAssignment $assignment): array => self::assignmentTrackingState($assignment))
            ->values()
            ->all();

        $team = app(CleaningBookingTeamPresentation::class);
        $session = $team->displaySession($record);
        if ($session !== null) {
            // Other service types may use session-scoped worker assignments.
            // Standard cleaning bookings are always independently identified.
            $sessionIsCompleted = $session->status === \Modules\Cleaning\Enums\CleaningBookingSessionStatus::Completed;
            $assignments = $session->workerAssignments()
                ->whereNull('released_at');
            if ($sessionIsCompleted) {
                $assignments->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value);
            } else {
                $assignments->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues());
            }
            $workers = $assignments
                ->with('worker.user')
                ->get()
                ->map(static fn (CleaningBookingSessionWorkerAssignment $assignment): array => self::sessionTrackingState($assignment))
                ->values()
                ->all();
        }

        if ($workers === [] && $record->worker_id !== null) {
            $workers[] = self::legacyWorkerTrackingState($record);
        }

        $counts = $team->counts($record);
        $requiredWorkers = $counts['required'];
        $activelyTrackedWorkers = collect($workers)
            ->filter(fn (array $worker): bool => (bool) ($worker['isTrackingActive'] ?? false))
            ->count();

        $status = $record->status instanceof CleaningBookingStatus
            ? $record->status
            : CleaningBookingStatus::tryFrom((string) $record->status);

        return [
            'bookingStatusLabel' => $status?->label() ?? (string) ($record->status?->value ?? $record->status ?? '-'),
            'requiredWorkers' => $requiredWorkers,
            'acceptedWorkers' => $counts['accepted'],
            'teamCountLabel' => $status === CleaningBookingStatus::Completed
                ? 'العاملون الذين أنجزوا المهمة' : 'الفريق المؤكد',
            'activelyTrackedWorkers' => $activelyTrackedWorkers,
            'destinationLatitude' => $record->address_latitude !== null ? (float) $record->address_latitude : null,
            'destinationLongitude' => $record->address_longitude !== null ? (float) $record->address_longitude : null,
            'workers' => $workers,
        ];
    }

    /** V2 has only the most recent location, not the legacy route-point history. */
    private static function sessionTrackingState(CleaningBookingSessionWorkerAssignment $assignment): array
    {
        $worker = $assignment->worker;
        $status = (string) ($assignment->status?->value ?? $assignment->status);
        $lat = $assignment->last_latitude;
        $lng = $assignment->last_longitude;
        $hasCoordinates = $lat !== null && $lng !== null;
        $routePoints = $hasCoordinates ? [[
            'latitude' => (float) $lat,
            'longitude' => (float) $lng,
            'recordedAt' => self::dateTime($assignment->location_updated_at),
        ]] : [];

        return [
            'assignmentId' => 'session-'.$assignment->id,
            'workerId' => $assignment->worker_id,
            'name' => $worker?->user?->name ?? $worker?->first_name ?? 'عامل غير متاح',
            'status' => $status,
            'statusLabel' => self::workerAssignmentStatusLabel($status),
            'statusColor' => self::workerAssignmentStatusColor($status),
            'startedTravelAt' => self::dateTime($assignment->started_travel_at),
            'arrivedAt' => self::dateTime($assignment->arrived_at),
            'locationUpdatedAt' => self::dateTime($assignment->location_updated_at),
            'latitude' => $lat,
            'longitude' => $lng,
            'hasCoordinates' => $hasCoordinates,
            'routePoints' => $routePoints,
            'routePointsCount' => count($routePoints),
            'trackingLabel' => self::trackingLabel($status, $assignment->started_travel_at, $assignment->arrived_at, $lat, $lng),
            'trackingColor' => self::trackingColor($status, $assignment->started_travel_at, $assignment->arrived_at),
            'locationEmptyLabel' => self::locationEmptyLabel($status, $assignment->started_travel_at, $assignment->arrived_at),
            'isTrackingActive' => self::isTrackingActive($status, $assignment->started_travel_at, $assignment->arrived_at),
        ];
    }

    /** @return array<string, mixed> */
    private static function assignmentTrackingState(CleaningBookingWorkerAssignment $assignment): array
    {
        $worker = $assignment->worker;
        $status = $assignment->status instanceof CleaningBookingWorkerAssignmentStatus
            ? $assignment->status->value
            : (string) $assignment->status;
        $attributes = $assignment->getAttributes();
        $latitudeValue = $attributes['last_latitude'] ?? null;
        $longitudeValue = $attributes['last_longitude'] ?? null;
        $latitude = $latitudeValue !== null ? (float) $latitudeValue : null;
        $longitude = $longitudeValue !== null ? (float) $longitudeValue : null;
        $locationUpdatedAt = $attributes['location_updated_at'] ?? null;
        $locationPoints = $assignment->relationLoaded('locationPoints')
            ? $assignment->locationPoints
            : collect();
        $routePoints = $locationPoints
            ->map(fn (CleaningBookingWorkerLocationPoint $point): array => self::routePointState($point))
            ->values()
            ->all();

        $latestPoint = $locationPoints->last();
        if (($latitude === null || $longitude === null) && $latestPoint instanceof CleaningBookingWorkerLocationPoint) {
            $latitude = (float) $latestPoint->latitude;
            $longitude = (float) $latestPoint->longitude;
            $locationUpdatedAt = $latestPoint->recorded_at;
        }

        if ($routePoints === [] && $latitude !== null && $longitude !== null) {
            $routePoints[] = [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'recordedAt' => self::dateTime($locationUpdatedAt),
            ];
        }

        return [
            'assignmentId' => $assignment->id,
            'workerId' => $assignment->worker_id,
            'name' => $worker?->user?->name ?? $worker?->first_name ?? 'عامل غير متاح',
            'phone' => $worker?->user?->phone,
            'averageRating' => $worker?->average_rating !== null ? (float) $worker->average_rating : null,
            'status' => $status,
            'statusLabel' => self::workerAssignmentStatusLabel($status),
            'statusColor' => self::workerAssignmentStatusColor($status),
            'acceptedAt' => self::dateTime($assignment->accepted_at),
            'startedTravelAt' => self::dateTime($assignment->started_travel_at),
            'arrivedAt' => self::dateTime($assignment->arrived_at),
            'locationUpdatedAt' => self::dateTime($locationUpdatedAt),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'hasCoordinates' => $latitude !== null && $longitude !== null,
            'routePoints' => $routePoints,
            'routePointsCount' => count($routePoints),
            'trackingLabel' => self::trackingLabel($status, $assignment->started_travel_at, $assignment->arrived_at, $latitude, $longitude),
            'trackingColor' => self::trackingColor($status, $assignment->started_travel_at, $assignment->arrived_at),
            'locationEmptyLabel' => self::locationEmptyLabel($status, $assignment->started_travel_at, $assignment->arrived_at),
            'isTrackingActive' => self::isTrackingActive($status, $assignment->started_travel_at, $assignment->arrived_at),
        ];
    }

    /** @return array<string, mixed> */
    private static function legacyWorkerTrackingState(CleaningBooking $record): array
    {
        $worker = $record->worker;
        $status = $record->status instanceof CleaningBookingStatus
            ? $record->status->value
            : (string) $record->status;
        $attributes = $record->getAttributes();
        $latitudeValue = $attributes['last_worker_latitude'] ?? null;
        $longitudeValue = $attributes['last_worker_longitude'] ?? null;
        $latitude = $latitudeValue !== null ? (float) $latitudeValue : null;
        $longitude = $longitudeValue !== null ? (float) $longitudeValue : null;
        $locationUpdatedAt = $attributes['worker_location_updated_at'] ?? null;
        $locationPoints = DatabaseSchema::hasTable('cleaning_booking_worker_location_points')
            ? CleaningBookingWorkerLocationPoint::query()
                ->where('cleaning_booking_id', $record->id)
                ->where('worker_id', $record->worker_id)
                ->orderBy('recorded_at')
                ->get()
            : collect();
        $routePoints = $locationPoints
            ->map(fn (CleaningBookingWorkerLocationPoint $point): array => self::routePointState($point))
            ->values()
            ->all();

        $latestPoint = $locationPoints->last();
        if (($latitude === null || $longitude === null) && $latestPoint instanceof CleaningBookingWorkerLocationPoint) {
            $latitude = (float) $latestPoint->latitude;
            $longitude = (float) $latestPoint->longitude;
            $locationUpdatedAt = $latestPoint->recorded_at;
        }

        if ($routePoints === [] && $latitude !== null && $longitude !== null) {
            $routePoints[] = [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'recordedAt' => self::dateTime($locationUpdatedAt),
            ];
        }

        return [
            'assignmentId' => null,
            'workerId' => $record->worker_id,
            'name' => $worker?->user?->name ?? $worker?->first_name ?? 'عامل غير متاح',
            'phone' => $worker?->user?->phone,
            'averageRating' => $worker?->average_rating !== null ? (float) $worker->average_rating : null,
            'status' => $status,
            'statusLabel' => ($record->status instanceof CleaningBookingStatus) ? $record->status->label() : $status,
            'statusColor' => self::bookingStatusColor($status),
            'acceptedAt' => '-',
            'startedTravelAt' => self::dateTime($record->started_travel_at),
            'arrivedAt' => self::dateTime($record->arrived_at),
            'locationUpdatedAt' => self::dateTime($locationUpdatedAt),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'hasCoordinates' => $latitude !== null && $longitude !== null,
            'routePoints' => $routePoints,
            'routePointsCount' => count($routePoints),
            'trackingLabel' => self::trackingLabel($status, $record->started_travel_at, $record->arrived_at, $latitude, $longitude),
            'trackingColor' => self::trackingColor($status, $record->started_travel_at, $record->arrived_at),
            'locationEmptyLabel' => self::locationEmptyLabel($status, $record->started_travel_at, $record->arrived_at),
            'isTrackingActive' => self::isTrackingActive($status, $record->started_travel_at, $record->arrived_at),
        ];
    }

    /** @return array{latitude:float,longitude:float,recordedAt:string} */
    private static function routePointState(CleaningBookingWorkerLocationPoint $point): array
    {
        return [
            'latitude' => (float) $point->latitude,
            'longitude' => (float) $point->longitude,
            'recordedAt' => self::dateTime($point->recorded_at),
        ];
    }

    private static function workerAssignmentStatusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'قيد الانتظار',
            'accepted' => 'مقبول',
            'accepted_waiting_for_order_start' => 'مقبول وبانتظار بدء الطلب',
            'awaiting_start_verification' => 'بانتظار التحقق من البدء',
            'start_approved' => 'تمت الموافقة على البدء',
            'in_progress' => 'قيد التنفيذ',
            'awaiting_customer_completion' => 'بانتظار تأكيد العميل',
            'time_extension_requested' => 'تم طلب تمديد الوقت',
            'completed' => 'مكتمل',
            'rejected' => 'مرفوض',
            'withdrawn' => 'منسحب',
            'cancelled' => 'ملغى',
            default => $status !== '' ? $status : '-',
        };
    }

    private static function workerAssignmentStatusColor(string $status): string
    {
        return match ($status) {
            'completed' => 'success',
            'rejected', 'cancelled' => 'danger',
            'withdrawn' => 'warning',
            'in_progress', 'time_extension_requested' => 'primary',
            'accepted', 'accepted_waiting_for_order_start', 'awaiting_start_verification', 'start_approved', 'awaiting_customer_completion' => 'info',
            default => 'gray',
        };
    }

    private static function bookingStatusColor(string $status): string
    {
        return match ($status) {
            'completed' => 'success',
            'cancelled' => 'danger',
            'pending', 'time_extension_requested', 'under_dispute' => 'warning',
            'in_progress' => 'primary',
            'worker_assigned', 'awaiting_start_verification', 'awaiting_worker_start_confirmation', 'awaiting_customer_completion' => 'info',
            default => 'gray',
        };
    }

    private static function trackingLabel(
        string $status,
        mixed $startedTravelAt,
        mixed $arrivedAt,
        ?float $latitude,
        ?float $longitude,
    ): string {
        if (self::isTerminalWorkerStatus($status)) {
            return 'التتبع متوقف';
        }

        if ($arrivedAt !== null) {
            return 'وصل إلى الموقع';
        }

        if ($startedTravelAt !== null && $latitude !== null && $longitude !== null) {
            return 'يتجه إلى الموقع';
        }

        if ($startedTravelAt !== null) {
            return 'بانتظار تحديث الموقع';
        }

        return 'لم يبدأ التوجه';
    }

    private static function trackingColor(string $status, mixed $startedTravelAt, mixed $arrivedAt): string
    {
        if (self::isTerminalWorkerStatus($status)) {
            return $status === 'completed' ? 'success' : 'gray';
        }

        if ($arrivedAt !== null) {
            return 'success';
        }

        if ($startedTravelAt !== null) {
            return 'primary';
        }

        return 'gray';
    }

    private static function locationEmptyLabel(string $status, mixed $startedTravelAt, mixed $arrivedAt): string
    {
        if (self::isTerminalWorkerStatus($status)) {
            return 'لا توجد إحداثيات محفوظة لهذا العامل.';
        }

        if ($arrivedAt !== null) {
            return 'تم تسجيل وصول العامل بدون إحداثيات محفوظة.';
        }

        if ($startedTravelAt !== null) {
            return 'بدأ العامل التوجه، وبانتظار أول تحديث للموقع من التطبيق.';
        }

        return 'سيظهر موقع العامل هنا بعد أن يبدأ التوجه إلى الطلب.';
    }

    private static function isTrackingActive(string $status, mixed $startedTravelAt, mixed $arrivedAt): bool
    {
        return ! self::isTerminalWorkerStatus($status)
            && $startedTravelAt !== null
            && $arrivedAt === null;
    }

    private static function isTerminalWorkerStatus(string $status): bool
    {
        return in_array($status, ['completed', 'cancelled', 'rejected', 'withdrawn'], true);
    }

    private static function dateTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            $timezone = (string) config('app.dashboard_timezone', 'Asia/Damascus');
            $formatted = Carbon::parse($value)->setTimezone($timezone)->format('Y-m-d h:i A');

            return str_replace(['AM', 'PM'], ['ص', 'م'], $formatted);
        } catch (Throwable) {
            return (string) $value;
        }
    }

    private static function hasPermission(string $permission): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if ($user->hasAnyRole(['admin', 'Super Admin'])) {
            return true;
        }

        return $user->can($permission);
    }
}
