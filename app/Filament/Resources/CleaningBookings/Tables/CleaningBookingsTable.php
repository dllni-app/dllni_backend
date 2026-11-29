<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Tables;

use App\Filament\Resources\CleaningBookings\Actions\CancelCleaningBookingAction;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Models\Worker;
use App\Models\User;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Modules\Cleaning\Enums\CleaningAssignmentMode;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Models\CleaningSupervisorAssignment;
use Modules\Cleaning\Services\CleaningBookingAdminPricingService;
use Modules\Cleaning\Services\CleaningBookingFinancialExposureService;
use Modules\Cleaning\Services\CleaningBookingTeamPresentation;
use Modules\Cleaning\Services\CleaningBookingTeamService;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3DailyBookingProjection;
use Modules\Cleaning\Services\CleaningV3DisplayFormatter;
use Modules\Cleaning\Services\CleaningLifecycleNotificationService;
use Modules\Cleaning\Services\CleaningMaterialInventoryService;
use Modules\User\Services\UserCleaningOrderEstimationService;
use Throwable;

final class CleaningBookingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('booking_number')
                    ->label(__('cleaning_admin.booking_workspace.booking'))
                    ->formatStateUsing(fn (string $state): string => CleaningBooking::displayNumber($state))
                    ->description(fn (CleaningBooking $record): string => $record->dashboardKindLabel())
                    ->url(fn (CleaningBooking $record): ?string => CleaningBookingResource::canView($record)
                        ? CleaningBookingResource::getUrl('view', ['record' => $record]) : null)
                    ->weight(FontWeight::Medium)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('booking_number', 'like', '%'.ltrim($search, '#').'%'))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('cleaning_admin.booking_workspace.status'))
                    ->badge()
                    ->color(fn ($state): string => self::statusColor($state))
                    ->formatStateUsing(function ($state, CleaningBooking $record): string {
                        $daily = app(CleaningV3DailyBookingProjection::class)->present($record);
                        return $daily === null ? self::statusLabel($state) : CleaningV3DisplayFormatter::state($daily['state']);
                    }),
                TextColumn::make('booking_kind')
                    ->label(self::headerLabel('نوع الحجز', 'يميز بين تنظيف عادي، تنظيف عميق، وطلب مساعدة مناسبة.'))
                    ->getStateUsing(fn (CleaningBooking $record): string => $record->dashboardKindLabel())
                    ->badge()
                    ->color(fn (CleaningBooking $record): string => $record->dashboardKindColor())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('event_progress')
                    ->label(self::headerLabel('تقدم المناسبة', 'عدد أيام المناسبة المكتملة من إجمالي أيام التنفيذ.'))
                    ->getStateUsing(function (CleaningBooking $record): string {
                        if (! $record->isEventAssistanceBooking() || $record->sessions->isEmpty()) {
                            return '-';
                        }

                        $completed = $record->sessions->filter(
                            fn ($session): bool => ($session->status?->value ?? (string) $session->status)
                                === CleaningBookingSessionStatus::Completed->value,
                        )->count();

                        return $completed.' / '.$record->sessions->count();
                    })
                    ->badge()
                    ->color('info')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('event_next_appointment')
                    ->label(self::headerLabel('موعد المناسبة القادم', 'أقرب يوم تنفيذ غير منتهٍ ضمن نفس رقم الحجز.'))
                    ->getStateUsing(function (CleaningBooking $record): string {
                        if (! $record->isEventAssistanceBooking()) {
                            return '-';
                        }

                        $next = $record->sessions->first(function ($session): bool {
                            $status = $session->status?->value ?? (string) $session->status;

                            return ! in_array($status, CleaningBookingSessionStatus::terminalValues(), true);
                        });

                        if ($next === null) {
                            return '-';
                        }

                        return $next->scheduled_date?->format('Y-m-d').' '.self::time($next->scheduled_time);
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('cancelled_by_role')
                    ->label(self::headerLabel('مصدر الإلغاء', 'يوضح الجهة التي ألغت الحجز.'))
                    ->badge()
                    ->color(fn ($state): string => self::cancellationSourceColor($state))
                    ->formatStateUsing(fn ($state): string => self::cancellationSourceLabel($state))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('customer.name')
                    ->label(__('cleaning_admin.booking_workspace.customer'))
                    ->searchable(),
                TextColumn::make('assigned_workers')
                    ->label(self::headerLabel('العاملون المستلمون', 'العاملون المقبولون لهذا الطلب.'))
                    ->getStateUsing(fn (CleaningBooking $record): array => self::assignedWorkerNames($record))
                    ->badge()
                    ->color('success')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('preferred_workers')
                    ->label(self::headerLabel('العاملون المفضلون', 'قد يحتوي الحجز على أكثر من عامل مفضل.'))
                    ->getStateUsing(fn (CleaningBooking $record): array => self::preferredWorkerNames($record))
                    ->badge()
                    ->color('info')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('number_of_workers')
                    ->label(self::headerLabel('عدد العاملين المطلوب', 'عدد العاملين المطلوبين لتنفيذ الحجز.'))
                    ->formatStateUsing(fn ($state): string => self::integer($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('estimated_duration_display')
                    ->label(self::headerLabel('مدة العمل المتوقعة', 'المدة التقديرية للعمل في هذا الحجز بالساعات.'))
                    ->getStateUsing(fn (CleaningBooking $record): string => CleaningV3DisplayFormatter::duration(
                        app(CleaningV3DailyBookingProjection::class)->present($record)['durationMinutes']
                            ?? (int) round(max(0.0, (float) ($record->estimated_hours ?: $record->total_hours ?: 0)) * 60)
                    ))
                    ->badge()
                    ->color('info')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('team_progress')
                    ->label(__('cleaning_admin.booking_workspace.team'))
                    ->extraAttributes(['dir' => 'ltr', 'style' => 'unicode-bidi:isolate'])
                    ->getStateUsing(function (CleaningBooking $record): string {
                        $counts = app(CleaningBookingTeamPresentation::class)->counts($record, preferLoaded: true);
                        return $counts['accepted'].' / '.$counts['required'];
                    }),
                TextColumn::make('dispatch_deadline')
                    ->label(__('cleaning_admin.dispatch.deadline'))
                    ->state(fn (CleaningBooking $record): ?string => app(CleaningOperationsReportingService::class)->dispatchReviewRows($record)[0]['deadline'] ?? null)
                    ->description(function (CleaningBooking $record): ?string {
                        $row = app(CleaningOperationsReportingService::class)->dispatchReviewRows($record)[0] ?? null;
                        return $row === null ? null : __('cleaning_admin.dispatch.states.'.$row['status']);
                    })
                    ->visible(fn ($livewire): bool => \App\Filament\Resources\CleaningV3VisitDispatches\CleaningV3VisitDispatchResource::canViewAny()
                        && ($livewire->activeTab === 'understaffed' || data_get($livewire->tableFilters, 'review_condition.value') === 'understaffed'))
                    ->placeholder('—'),
                TextColumn::make('accepted_workers')
                    ->label(self::headerLabel('العاملون المقبولون', 'عدد العمال المقبولين لهذا الطلب.'))
                    ->getStateUsing(fn (CleaningBooking $record): int => app(CleaningBookingTeamPresentation::class)->counts($record, preferLoaded: true)['accepted'])
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'info' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('remaining_workers')
                    ->label(self::headerLabel('العاملون المتبقون', 'العدد المتبقي من العمال لتنفيذ هذا الطلب.'))
                    ->getStateUsing(fn (CleaningBooking $record): int => app(CleaningBookingTeamPresentation::class)->counts($record, preferLoaded: true)['remaining'])
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'success')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('property_details.event_type')
                    ->label(self::headerLabel('نوع المناسبة', 'نوع المناسبة في طلبات مساعدة المناسبات.'))
                    ->formatStateUsing(fn (?string $state): string => self::eventTypeLabel($state))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('scheduled_date')
                    ->label(__('cleaning_admin.booking_workspace.appointment'))
                    ->date('Y-m-d')
                    ->description(fn (CleaningBooking $record): string => self::time($record->scheduled_time))
                    ->sortable(),
                TextColumn::make('scheduled_time')
                    ->label(self::headerLabel('الوقت', 'وقت بداية الخدمة بنظام 12 ساعة.'))
                    ->formatStateUsing(fn ($state): string => self::time($state))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_price')
                    ->label(__('cleaning_admin.booking_workspace.amount'))
                    ->formatStateUsing(fn ($state, CleaningBooking $record): string => ($record->getAttributes()['contract_version'] ?? null) === 'v3'
                        ? CleaningV3DisplayFormatter::money($record->getRawOriginal('total_price')) : self::money($state))
                    ->weight(FontWeight::Bold)
                    ->color('gray')
                    ->tooltip(fn (CleaningBooking $record): string => self::priceFormula($record))
                    ->sortable(),
                TextColumn::make('worker_payout')
                    ->label(__('cleaning_admin.booking_workspace.assignment_amount'))
                    ->getStateUsing(fn (CleaningBooking $record): ?string => $record->contract_version === 'v3'
                        ? (($amount = app(CleaningBookingFinancialExposureService::class)->v3AssignmentAmounts($record)['total'] ?? null) === null
                            ? null : CleaningV3DisplayFormatter::money($amount))
                        : self::money(self::workerPayoutAmount($record)))
                    ->placeholder(__('cleaning_admin.booking_workspace.unavailable'))
                    ->weight(FontWeight::Bold)
                    ->color('info')
                    ->tooltip(fn (CleaningBooking $record): string => self::workerPayoutFormula($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('disputes_count')
                    ->getStateUsing(fn (CleaningBooking $record): int => (int) ($record->disputes_count ?? 0))
                    ->label(self::headerLabel('عدد النزاعات', 'عدد النزاعات المرتبطة بالحجز.'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('cleaning_admin.booking_workspace.created'))
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with([
                    'sessions.workerAssignments.worker.user',
                ])
                ->withCount([
                    'disputes',
                    'rooms',
                    'acceptedWorkerAssignments',
                ]))
            ->filters([
                Filter::make('scheduled_range')
                    ->label(__('cleaning_admin.booking_workspace.date_range'))
                    ->schema([
                        DatePicker::make('from')->label(__('cleaning_admin.booking_workspace.from')),
                        DatePicker::make('until')->label(__('cleaning_admin.booking_workspace.until'))->afterOrEqual('from'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;
                        if (! $from && ! $until) {
                            return $query;
                        }
                        $date = fn (Builder $q): Builder => $q
                            ->when($from, fn (Builder $q): Builder => $q->whereDate('scheduled_date', '>=', $from))
                            ->when($until, fn (Builder $q): Builder => $q->whereDate('scheduled_date', '<=', $until));
                        return $query->where(fn (Builder $q): Builder => $q
                            ->whereHas('sessions', fn (Builder $s): Builder => $date($s)->where('status', '!=', 'superseded'))
                            ->orWhere(fn (Builder $legacy): Builder => $date($legacy)->whereDoesntHave('sessions')));
                    }),
                Filter::make('operational_hold')
                    ->label(__('cleaning_admin.booking_workspace.hold'))
                    ->query(fn (Builder $query): Builder => app(CleaningOperationsReportingService::class)->heldBookingsQuery($query)),
                SelectFilter::make('review_condition')
                    ->label(__('cleaning_admin.booking_workspace.review_type'))
                    ->options(fn (): array => [
                        'understaffed' => __('cleaning_admin.booking_workspace.understaffed'),
                        'supervisor_review' => __('cleaning_admin.booking_workspace.supervisor_review'),
                        'preparation_review' => __('cleaning_admin.booking_workspace.preparation_review'),
                        ...(\Modules\Cleaning\Services\CleaningV3CashSettlementService::authorized() ? [
                            'financial_review' => __('cleaning_admin.booking_workspace.financial_review'),
                        ] : []),
                        ...(\App\Filament\Resources\CleaningScheduleChangeRequests\CleaningScheduleChangeRequestResource::canViewAny() ? [
                            'pending_schedule_change' => __('cleaning_admin.booking_workspace.pending_schedule_change'),
                        ] : []),
                        'pending_price_change' => __('cleaning_admin.booking_workspace.pending_price_change'),
                        'pending_extension' => __('cleaning_admin.booking_workspace.pending_extension'),
                        ...(\App\Filament\Resources\CleaningCustomerIncidents\CleaningCustomerIncidentResource::canViewAny() ? [
                            'customer_incident' => __('cleaning_admin.booking_workspace.customer_incident'),
                        ] : []),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $reporting = app(CleaningOperationsReportingService::class);
                        return match ($data['value'] ?? null) {
                            'understaffed' => $reporting->understaffedBookingsQuery($query),
                            'supervisor_review' => $reporting->supervisorReviewBookingsQuery($query),
                            'preparation_review' => $reporting->preparationReviewBookingsQuery($query),
                            'financial_review' => \Modules\Cleaning\Services\CleaningV3CashSettlementService::authorized()
                                ? $reporting->financialReviewBookingsQuery($query) : $query->whereRaw('1 = 0'),
                            'pending_schedule_change' => \App\Filament\Resources\CleaningScheduleChangeRequests\CleaningScheduleChangeRequestResource::canViewAny()
                                ? $reporting->pendingScheduleChangesQuery($query) : $query->whereRaw('1 = 0'),
                            'pending_price_change' => $reporting->pendingPriceChangesQuery($query),
                            'pending_extension' => $reporting->pendingExtensionsQuery($query),
                            'customer_incident' => \App\Filament\Resources\CleaningCustomerIncidents\CleaningCustomerIncidentResource::canViewAny()
                                ? $reporting->customerIncidentBookingsQuery($query) : $query->whereRaw('1 = 0'),
                            default => $query,
                        };
                    }),
                Filter::make('worker')
                    ->label(__('cleaning_admin.booking_workspace.worker'))
                    ->schema([
                        Select::make('id')->label(__('cleaning_admin.booking_workspace.worker'))->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => self::assignedWorkersQuery()
                                ->where('first_name', 'like', '%'.$search.'%')->orderBy('first_name')->limit(50)->pluck('first_name', 'id')->all())
                            ->getOptionLabelUsing(fn ($value): ?string => self::assignedWorkersQuery()->whereKey($value)->value('first_name')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (! filled($data['id'] ?? null)) {
                            return $query;
                        }
                        $workerId = (int) $data['id'];
                        return $query->where(fn (Builder $scope): Builder => $scope
                            ->whereHas('sessions', fn (Builder $session): Builder => $session
                                ->where('status', '!=', 'superseded')
                                ->whereHas('workerAssignments', fn (Builder $assignment): Builder => $assignment
                                    ->where('worker_id', $workerId)->whereNull('released_at')
                                    ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())))
                            ->orWhere(fn (Builder $legacy): Builder => $legacy->whereDoesntHave('sessions')
                                ->where(fn (Builder $assignment): Builder => $assignment
                                    ->whereHas('acceptedWorkerAssignments', fn (Builder $a): Builder => $a->where('worker_id', $workerId))
                                    ->orWhere('worker_id', $workerId))));
                    }),
                Filter::make('supervisor')
                    ->label(__('cleaning_admin.booking_workspace.supervisor'))
                    ->schema([
                        Select::make('id')->label(__('cleaning_admin.booking_workspace.supervisor'))->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => self::assignedSupervisorsQuery()
                                ->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                            ->getOptionLabelUsing(fn ($value): ?string => self::assignedSupervisorsQuery()->whereKey($value)->value('name')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['id'] ?? null),
                        fn (Builder $q): Builder => $q->whereHas('supervisorAssignments', fn (Builder $a): Builder => $a
                            ->where('supervisor_user_id', (int) $data['id'])->where('active_slot', 1)->whereNull('released_at')),
                    )),
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(collect(CleaningBookingStatus::cases())->mapWithKeys(fn (CleaningBookingStatus $case): array => [$case->value => $case->label()])->all()),
                Filter::make('has_dispute')
                    ->label('يوجد نزاع')
                    ->query(fn (Builder $query): Builder => $query->whereHas('disputes')),
                Filter::make('has_late_session')
                    ->label('يوجد بلاغ تأخر')
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'sessions.workerAssignments',
                        fn (Builder $assignmentQuery): Builder => $assignmentQuery->whereNotNull('late_reported_at')->whereNull('attendance_resolved_at'),
                    )),
                Filter::make('has_no_travel_session')
                    ->label('يوجد بلاغ عدم تنقل')
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'sessions.workerAssignments',
                        fn (Builder $assignmentQuery): Builder => $assignmentQuery->whereNotNull('no_travel_reported_at')->whereNull('attendance_resolved_at'),
                    )),
                Filter::make('scheduled_today')
                    ->label('مجدول اليوم')
                    ->query(fn (Builder $query): Builder => app(CleaningOperationsReportingService::class)->scheduledBookingsQuery($query)),
                Filter::make('active_search')
                    ->label('بحث نشط عن العمال')
                    ->query(fn (Builder $query): Builder => app(CleaningOperationsReportingService::class)->searchingBookingsQuery($query)),
                Filter::make('multi_day_event')
                    ->label('مناسبة متعددة الأيام')
                    ->query(fn (Builder $query): Builder => $query
                        ->where('property_type', UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE)
                        ->has('sessions', '>', 1)),
                Filter::make('partially_completed')
                    ->label('منفذ جزئياً')
                    ->query(fn (Builder $query): Builder => $query->where('status', CleaningBookingStatus::PartiallyCompleted->value)),
                Filter::make('has_cancelled_sessions')
                    ->label('يوجد أيام ملغاة')
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'sessions',
                        fn (Builder $sessions): Builder => $sessions->where('status', CleaningBookingSessionStatus::Cancelled->value),
                    )),
                Filter::make('partial_team')
                    ->label('فريق جزئي')
                    ->query(fn (Builder $query): Builder => self::teamCompletenessQuery($query, false)),
                Filter::make('fulfilled_team')
                    ->label('فريق مكتمل')
                    ->query(fn (Builder $query): Builder => self::teamCompletenessQuery($query, true)),
                SelectFilter::make('property_type')
                    ->label('نوع الحجز / العقار')
                    ->options([
                        UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE => 'مساعدة مناسبة',
                        'apartment' => 'تنظيف شقة',
                        'villa' => 'تنظيف فيلا',
                        'house' => 'تنظيف منزل',
                        'office' => 'تنظيف مكتب',
                        'studio' => 'تنظيف استوديو',
                    ]),
            ])
            ->recordActions([
                ViewAction::make()->label(__('cleaning_admin.shared.actions.view')),
                ActionGroup::make([
                Action::make('change_room_quantity')
                    ->label('تعديل عدد الغرف')
                    ->icon('heroicon-o-home-modern')
                    ->color('primary')
                    ->visible(fn (CleaningBooking $record): bool => in_array($record->status, [
                        CleaningBookingStatus::Pending,
                        CleaningBookingStatus::WorkerAssigned,
                    ], true) && ! self::isEventAssistance($record)
                        && (string) ($record->booking_kind ?? '') !== 'open_time'
                        && $record->started_travel_at === null
                        && ! $record->sessions()->exists()
                        && empty((array) data_get($record->property_details, '_time_period_v2', []))
                        && CleaningBookingResource::canEdit($record))
                    ->modalHeading('تعديل عدد الغرف وإعادة احتساب السعر')
                    ->modalDescription('أدخل العدد النهائي لغرف نوع وحجم محددين. سيحسب النظام مدة التنفيذ والسعر وحصص العمال من جديد. لا يُسمح بالتعديل بعد بدء الرحلة.')
                    ->form([
                        Select::make('room_type')
                            ->label('نوع الغرفة')
                            ->options([
                                'bedroom' => 'غرفة نوم',
                                'bathroom' => 'حمام',
                                'kitchen' => 'مطبخ',
                                'living_room' => 'صالة',
                                'balcony' => 'بلكون',
                                'corridor' => 'موزع',
                                'shed' => 'سقيفة',
                            ])->required(),
                        Select::make('room_size')
                            ->label('حجم الغرفة')
                            ->options([
                                'small' => 'صغيرة',
                                'medium' => 'متوسطة',
                                'large' => 'كبيرة',
                            ])->required(),
                        TextInput::make('quantity')
                            ->label('العدد النهائي لهذا النوع والحجم')
                            ->numeric()->minValue(0)->maxValue(30)->required(),
                    ])
                    ->action(function (CleaningBooking $record, array $data): void {
                        try {
                            $updated = DB::transaction(function () use ($record, $data): CleaningBooking {
                                $booking = CleaningBooking::query()
                                    ->whereKey($record->getKey())
                                    ->lockForUpdate()
                                    ->firstOrFail();

                                if ($booking->status === CleaningBookingStatus::PartiallyCompleted) {
                                    throw new InvalidArgumentException('Partially completed bookings cannot change room quantities.');
                                }

                                return app(CleaningBookingAdminPricingService::class)->setRoomQuantity(
                                    $booking,
                                    (string) $data['room_type'],
                                    (string) $data['room_size'],
                                    (int) $data['quantity'],
                                );
                            });
                        } catch (Throwable $exception) {
                            Notification::make()
                                ->title('تعذر تعديل الغرف')
                                ->body($exception->getMessage())
                                ->danger()->persistent()->send();

                            return;
                        }

                        $record->setRawAttributes($updated->getAttributes(), true);
                        Notification::make()
                            ->title('تم تحديث الغرف والسعر والمدة وحصص العمال')
                            ->success()->send();
                    }),
                Action::make('change_base_price')
                    ->label('تعديل السعر الأساسي')
                    ->icon('heroicon-o-currency-dollar')
                    ->color('warning')
                    ->visible(fn (CleaningBooking $record): bool => in_array($record->status, [
                        CleaningBookingStatus::Pending,
                        CleaningBookingStatus::WorkerAssigned,
                    ], true) && ! self::isEventAssistance($record)
                        && (string) ($record->booking_kind ?? '') !== 'open_time'
                        && $record->started_travel_at === null
                        && ! $record->sessions()->exists()
                        && empty((array) data_get($record->property_details, '_time_period_v2', []))
                        && CleaningBookingResource::canEdit($record))
                    ->modalHeading('تعديل السعر الأساسي للطلب')
                    ->modalDescription('تعديل إداري للسعر الأساسي؛ يتم إعادة حساب الإجمالي وحصص العمال والعمولة ورسوم التنقل قبل إتمام الطلب.')
                    ->form([
                        TextInput::make('base_price')
                            ->label('السعر الأساسي الجديد')
                            ->default(fn (CleaningBooking $record): float => (float) ($record->base_price ?? 0))
                            ->numeric()->minValue(1)->required(),
                    ])
                    ->action(function (CleaningBooking $record, array $data): void {
                        try {
                            $updated = DB::transaction(function () use ($record, $data): CleaningBooking {
                                $booking = CleaningBooking::query()
                                    ->whereKey($record->getKey())
                                    ->lockForUpdate()
                                    ->firstOrFail();

                                if ($booking->status === CleaningBookingStatus::PartiallyCompleted) {
                                    throw new InvalidArgumentException('Partially completed bookings cannot be repriced.');
                                }

                                return app(CleaningBookingAdminPricingService::class)->setBasePrice(
                                    $booking,
                                    (float) $data['base_price'],
                                );
                            });
                        } catch (Throwable $exception) {
                            Notification::make()
                                ->title('تعذر تعديل السعر')
                                ->body($exception->getMessage())
                                ->danger()->persistent()->send();

                            return;
                        }

                        $record->setRawAttributes($updated->getAttributes(), true);
                        Notification::make()
                            ->title('تم تحديث السعر وحصص العمال')
                            ->success()->send();
                    }),
                Action::make('add_worker')
                    ->label('إضافة عامل')
                    ->icon('heroicon-o-user-plus')
                    ->color('success')
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version !== 'v3' && in_array($record->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)
                        && $record->acceptedWorkerCount() < max(1, (int) ($record->number_of_workers ?? 1)))
                    ->modalHeading('إضافة عامل')
                    ->form([
                        Select::make('worker_id')
                            ->label('العامل')
                            ->options(fn (?CleaningBooking $record): array => self::activeWorkerOptions($record))
                            ->disableOptionWhen(fn (mixed $value): bool => str_starts_with((string) $value, 'disabled:'))
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (CleaningBooking $record, array $data): void {
                        $fromStatus = $record->status instanceof BackedEnum
                            ? (string) $record->status->value
                            : (string) $record->status;

                        try {
                            abort_if($record->fresh()->contract_version === 'v3', 409, 'V3_VISIT_SCOPED_ASSIGNMENT_REQUIRED');
                            $worker = Worker::query()->with('user')->findOrFail((int) $data['worker_id']);
                            self::assertDashboardWorkerEligibility($record, $worker);
                            $updated = app(CleaningBookingTeamService::class)->acceptWorker(
                                $record->fresh(['workerAssignments.worker.user']),
                                $worker,
                            );
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()
                                ->title('تعذر إضافة العامل')
                                ->body(self::workerAssignmentErrorMessage($exception->getMessage()))
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        $record->setRawAttributes($updated->getAttributes(), true);
                        self::notifyAdminWorkerAssignment($updated, $worker, $fromStatus);

                        Notification::make()->title('تمت إضافة العامل')->success()->send();
                    }),
                Action::make('release_worker')
                    ->label('إلغاء تعيين العامل')
                    ->icon('heroicon-o-user-minus')
                    ->color('warning')
                    ->visible(fn (CleaningBooking $record): bool => $record->contract_version !== 'v3' && in_array($record->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true) && $record->acceptedWorkerCount() > 0)
                    ->modalHeading('إلغاء تعيين العامل')
                    ->form([
                        Select::make('worker_id')
                            ->label('العامل')
                            ->options(fn (?CleaningBooking $record): array => self::acceptedWorkerOptions($record))
                            ->searchable()
                            ->required(),
                        TextInput::make('reason')->label('السبب')->maxLength(255),
                    ])
                    ->action(function (CleaningBooking $record, array $data): void {
                        abort_if($record->fresh()->contract_version === 'v3', 409, 'V3_VISIT_SCOPED_ASSIGNMENT_REQUIRED');
                        $worker = Worker::query()->with('user')->findOrFail((int) $data['worker_id']);
                        $updated = app(CleaningBookingTeamService::class)->rejectWorker(
                            $record->fresh(['workerAssignments.worker.user']),
                            $worker,
                            filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                            false,
                        );

                        $record->setRawAttributes($updated->getAttributes(), true);

                        Notification::make()->title('تم إلغاء تعيين العامل')->success()->send();
                    }),
                Action::make('replace_worker')
                    ->label('استبدال عامل')
                    ->icon('heroicon-o-arrow-path')
                    ->color('info')
                    ->visible(fn (CleaningBooking $record): bool => in_array(
                        $record->status,
                        [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned],
                        true,
                    ) && $record->acceptedWorkerCount() > 0
                        && CleaningBookingResource::canEdit($record))
                    ->modalHeading('استبدال عامل ضمن الفريق')
                    ->modalDescription('يتم استبدال العامل في عملية واحدة؛ إذا تعذرت إضافة البديل فلن يُحذف العامل الحالي.')
                    ->form([
                        Select::make('outgoing_worker_id')
                            ->label('العامل الحالي')
                            ->options(fn (?CleaningBooking $record): array => self::acceptedWorkerOptions($record))
                            ->searchable()
                            ->required(),
                        Select::make('incoming_worker_id')
                            ->label('العامل البديل')
                            ->options(fn (?CleaningBooking $record): array => self::activeWorkerOptions($record))
                            ->searchable()
                            ->required(),
                        TextInput::make('reason')->label('سبب الاستبدال')->maxLength(255),
                    ])
                    ->action(function (CleaningBooking $record, array $data): void {
                        $oldStatus = $record->status instanceof BackedEnum
                            ? (string) $record->status->value
                            : (string) $record->status;

                        try {
                            $outgoing = Worker::query()->with('user')->findOrFail((int) $data['outgoing_worker_id']);
                            $incoming = Worker::query()->with('user')->findOrFail((int) $data['incoming_worker_id']);
                            self::assertDashboardWorkerEligibility($record, $incoming);
                            $updated = app(CleaningBookingTeamService::class)->replaceWorkerByAdmin(
                                $record,
                                $outgoing,
                                $incoming,
                                filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                            );
                        } catch (Throwable $exception) {
                            Notification::make()
                                ->title('تعذر استبدال العامل')
                                ->body(self::workerAssignmentErrorMessage($exception->getMessage()))
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        $record->setRawAttributes($updated->getAttributes(), true);
                        self::notifyAdminWorkerAssignment($updated, $incoming, $oldStatus);
                        Notification::make()->title('تم استبدال العامل بنجاح')->success()->send();
                    }),
                CancelCleaningBookingAction::make(),
                EditAction::make()
                    ->label('تعديل كامل الحجز')
                    ->visible(fn (CleaningBooking $record): bool => CleaningBookingResource::canEdit($record)),
                ])->label(__('cleaning_admin.booking_workspace.more_actions')),
            ]);
    }

    private static function teamCompletenessQuery(Builder $query, bool $complete): Builder
    {
        // Exact non-event V3 execution only. Preserve the existing legacy/event
        // status-filter contract instead of reinterpreting historical groups.
        $event = UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE;
        $active = fn (Builder $session): Builder => $session->where('status', '!=', 'superseded');
        $statuses = CleaningBookingWorkerAssignmentStatus::acceptedValues();
        $countSql = "(SELECT COUNT(DISTINCT a.worker_id) FROM cleaning_booking_session_worker_assignments a
            WHERE a.cleaning_booking_session_id = cleaning_booking_sessions.id AND a.released_at IS NULL
            AND a.status IN (".implode(',', array_fill(0, count($statuses), '?')).")
            AND (cleaning_booking_sessions.status <> 'completed' OR a.status = 'completed'))";
        $requiredSql = 'CASE WHEN COALESCE(cleaning_booking_sessions.required_workers,1) < 1 THEN 1 ELSE COALESCE(cleaning_booking_sessions.required_workers,1) END';

        return $query->where(function (Builder $scope) use ($complete, $event, $active, $statuses, $countSql, $requiredSql): void {
            $scope->where(fn (Builder $daily): Builder => $daily->where('contract_version', 'v3')
                ->where(fn (Builder $kind): Builder => $kind->whereNull('property_type')->orWhere('property_type', '!=', $event))
                ->whereHas('sessions', $active, '=', 1)
                ->whereHas('sessions', fn (Builder $session): Builder => $active($session)
                    ->whereRaw($countSql.($complete ? ' >= ' : ' < ').$requiredSql, $statuses)
                    ->when(! $complete, fn (Builder $s): Builder => $s->whereRaw($countSql.' > 0', $statuses))))
                ->orWhere(function (Builder $legacy) use ($complete, $event): void {
                    $legacy->where(fn (Builder $contract): Builder => $contract->whereNull('contract_version')
                        ->orWhere('contract_version', '!=', 'v3')->orWhere('property_type', $event));
                    if ($complete) {
                        $legacy->whereIn('status', [CleaningBookingStatus::WorkerAssigned->value, CleaningBookingStatus::PartiallyCompleted->value]);
                    } else {
                        $legacy->whereIn('status', [CleaningBookingStatus::Pending->value, CleaningBookingStatus::PartiallyCompleted->value])
                            ->whereHas('acceptedWorkerAssignments');
                    }
                });
        });
    }

    private static function assignedWorkersQuery(): Builder
    {
        // Limit lookup options to workers already associated with cleaning
        // bookings that this resource's booking-view permission covers.
        return Worker::query()->where(fn (Builder $q): Builder => $q
            ->whereIn('id', CleaningBookingSessionWorkerAssignment::query()->select('worker_id'))
            ->orWhereIn('id', CleaningBookingWorkerAssignment::query()->select('worker_id'))
            ->orWhereIn('id', CleaningBooking::query()->select('worker_id')->whereNotNull('worker_id')));
    }

    private static function assignedSupervisorsQuery(): Builder
    {
        return User::query()->whereIn('id', CleaningSupervisorAssignment::query()->select('supervisor_user_id'));
    }

    private static function assertDashboardWorkerEligibility(CleaningBooking $booking, Worker $worker): void
    {
        if ($worker->user === null || ! (bool) $worker->user->is_active) {
            throw new InvalidArgumentException('Worker user account is inactive.');
        }

        $explicitlySelected = (int) $booking->preferred_worker_id === (int) $worker->id
            || ($booking->resolvedWorkerScope() === CleaningBooking::WORKER_SCOPE_SPECIFIC
                && in_array((int) $worker->id, $booking->specificWorkerIds(), true));
        if (! $explicitlySelected
            && ! app(\Modules\Cleaning\Services\CleaningGeographicDispatchService::class)->isWithinRadius($worker, $booking)) {
            throw new InvalidArgumentException('Worker is outside the current booking dispatch radius.');
        }
    }

    private static function notifyAdminWorkerAssignment(CleaningBooking $booking, Worker $worker, string $fromStatus): void
    {
        $requiredWorkers = max(1, (int) ($booking->number_of_workers ?? 1));
        $acceptedWorkers = $booking->acceptedWorkerCount();
        $remainingWorkers = max(0, $requiredWorkers - $acceptedWorkers);
        $occurredAt = $booking->updated_at?->toIso8601String() ?? now()->toIso8601String();
        $extraData = [
            'assignedWorkerId' => (int) $worker->id,
            'requiredWorkers' => $requiredWorkers,
            'acceptedWorkers' => $acceptedWorkers,
            'remainingWorkers' => $remainingWorkers,
        ];
        $templateContext = [
            'required_workers' => $requiredWorkers,
            'accepted_workers' => $acceptedWorkers,
            'remaining_workers' => $remainingWorkers,
        ];

        try {
            $notifications = app(CleaningLifecycleNotificationService::class);

            $notifications->notifyCustomer(
                booking: $booking,
                canonicalType: 'cleaning.booking.worker_assigned',
                action: 'worker_assigned_by_admin',
                actorRole: 'admin',
                fromStatus: $fromStatus,
                occurredAt: $occurredAt,
                extraData: $extraData,
                templateContext: $templateContext,
            );

            $notifications->notifyWorkerById(
                booking: $booking,
                workerId: (int) $worker->id,
                canonicalType: 'cleaning.booking.worker_assigned',
                action: 'worker_assigned_by_admin',
                actorRole: 'admin',
                fromStatus: $fromStatus,
                occurredAt: $occurredAt,
                extraData: $extraData,
                templateContext: $templateContext,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private static function assignedWorkerNames(CleaningBooking $record): array
    {
        $session = app(CleaningBookingTeamPresentation::class)->displaySession($record);
        if ($session !== null) {
            return $session->workerAssignments()->whereNull('released_at')
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
                ->with('worker.user')->get()
                ->map(static fn ($assignment): ?string => $assignment->worker?->first_name ?: $assignment->worker?->user?->name)
                ->filter(fn ($name): bool => filled($name))->unique()->values()->all();
        }

        $assignments = $record->relationLoaded('workerAssignments')
            ? $record->workerAssignments
            : $record->workerAssignments()->with('worker.user')->get();

        $names = $assignments
            ->filter(static fn ($assignment): bool => in_array(
                (string) ($assignment->status?->value ?? $assignment->status),
                CleaningBookingWorkerAssignmentStatus::acceptedValues(),
                true,
            ))
            ->map(static fn ($assignment): ?string => $assignment->worker?->first_name ?: $assignment->worker?->user?->name)
            ->toBase()
            ->filter(fn ($name): bool => filled($name))
            ->unique()
            ->values();

        if ($names->isEmpty() && $record->worker !== null) {
            $names->push($record->worker->first_name ?: $record->worker->user?->name);
        }

        return $names->filter(fn ($name): bool => filled($name))->unique()->values()->all();
    }

    private static function isEventAssistance(CleaningBooking $record): bool
    {
        return $record->isEventAssistanceBooking();
    }

    private static function preferredWorkerNames(CleaningBooking $record): array
    {
        $names = collect();

        if ($record->preferredWorker !== null) {
            $names->push($record->preferredWorker->first_name ?: $record->preferredWorker->user?->name);
        }

        $workerIds = $record->specificWorkerIds();
        if ($workerIds !== []) {
            foreach (Worker::query()->with('user')->whereIn('id', $workerIds)->get() as $worker) {
                $names->push($worker->first_name ?: $worker->user?->name);
            }
        }

        return $names->filter(fn ($name): bool => filled($name))->unique()->values()->all();
    }

    private static function statusLabel(CleaningBookingStatus|string|null $status): string
    {
        return self::normalizeStatus($status)?->label() ?? '-';
    }

    private static function statusColor(CleaningBookingStatus|string|null $status): string
    {
        return match (self::normalizeStatus($status)) {
            CleaningBookingStatus::Pending => 'warning',
            CleaningBookingStatus::WorkerAssigned,
            CleaningBookingStatus::AwaitingStartVerification,
            CleaningBookingStatus::AwaitingWorkerStartConfirmation => 'info',
            CleaningBookingStatus::InProgress,
            CleaningBookingStatus::TimeExtensionRequested => 'primary',
            CleaningBookingStatus::AwaitingCustomerCompletion,
            CleaningBookingStatus::UnderDispute => 'gray',
            CleaningBookingStatus::Completed => 'success',
            CleaningBookingStatus::Cancelled => 'danger',
            default => 'gray',
        };
    }

    private static function normalizeStatus(CleaningBookingStatus|string|null $status): ?CleaningBookingStatus
    {
        if ($status instanceof CleaningBookingStatus || $status === null) {
            return $status;
        }

        return CleaningBookingStatus::tryFrom($status);
    }

    private static function cancellationSourceLabel(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : $state;

        return match ((string) $value) {
            'customer' => 'ألغاه العميل',
            'worker' => 'ألغاه العامل',
            default => '-',
        };
    }

    private static function cancellationSourceColor(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : $state;

        return match ((string) $value) {
            'customer' => 'danger',
            'worker' => 'warning',
            default => 'gray',
        };
    }

    private static function money(mixed $amount): string
    {
        return self::integer($amount).' ل.س';
    }

    private static function integer(mixed $value): string
    {
        return number_format((int) round((float) ($value ?? 0)), 0, '.', ',');
    }

    private static function time(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            return Carbon::parse((string) $value)->format('h:i A');
        } catch (Throwable) {
            return (string) $value;
        }
    }

    private static function eventTypeLabel(?string $value): string
    {
        return match ($value) {
            'family_dinner' => 'عشاء عائلي',
            'birthday' => 'عيد ميلاد',
            'large_gathering' => 'تجمع كبير',
            'funeral' => 'عزاء',
            'other' => 'أخرى',
            null, '' => '-',
            default => $value,
        };
    }

    private static function priceFormula(CleaningBooking $record): string
    {
        if ($record->contract_version === 'v3') {
            return __('cleaning_admin.booking_workspace.amount_explanation');
        }
        return sprintf(
            'قيمة الخدمة %s، الإضافات %s، التنقل %s، رسوم الإلغاء %s، هامش الإدارة داخل الخدمة وليس إضافة على العميل %s، إجمالي العميل %s',
            self::money($record->base_price),
            self::money($record->addons_total),
            self::money($record->travel_fee),
            self::money($record->cancellation_fee),
            self::money($record->admin_margin_amount),
            self::money($record->total_price),
        );
    }

    private static function workerPayoutAmount(CleaningBooking $record): float
    {
        $assignments = $record->relationLoaded('workerAssignments')
            ? $record->workerAssignments
            : $record->workerAssignments()->get();

        $acceptedAssignments = $assignments->filter(
            static fn ($assignment): bool => in_array(
                (string) ($assignment->status?->value ?? $assignment->status),
                CleaningBookingWorkerAssignmentStatus::acceptedValues(),
                true,
            ),
        );

        if ($acceptedAssignments->isNotEmpty()) {
            return (float) $acceptedAssignments->sum('worker_amount');
        }

        if ($record->worker_id !== null && max(1, (int) ($record->number_of_workers ?? 1)) <= 1) {
            return max(0.0, (float) ($record->total_price ?? 0) - (float) ($record->admin_margin_amount ?? 0));
        }

        return 0.0;
    }

    private static function workerPayoutFormula(CleaningBooking $record): string
    {
        if ($record->contract_version === 'v3') {
            return __('cleaning_admin.booking_workspace.assignment_explanation');
        }
        $assignments = $record->relationLoaded('workerAssignments')
            ? $record->workerAssignments
            : $record->workerAssignments()->get();

        $acceptedAssignments = $assignments->filter(
            static fn ($assignment): bool => in_array(
                (string) ($assignment->status?->value ?? $assignment->status),
                CleaningBookingWorkerAssignmentStatus::acceptedValues(),
                true,
            ),
        );

        if ($acceptedAssignments->isNotEmpty()) {
            return sprintf(
                'الحصة %s + التنقل %s - هامش الإدارة %s = المستحق %s',
                self::money($acceptedAssignments->sum('service_share_amount')),
                self::money($acceptedAssignments->sum('travel_fee')),
                self::money($acceptedAssignments->sum('admin_margin_amount')),
                self::money($acceptedAssignments->sum('worker_amount')),
            );
        }

        return sprintf(
            'الإجمالي %s - هامش الإدارة %s = مستحق العامل %s',
            self::money($record->total_price),
            self::money($record->admin_margin_amount),
            self::money(self::workerPayoutAmount($record)),
        );
    }

    private static function activeWorkerOptions(?CleaningBooking $record): array
    {
        if ($record === null) {
            return [];
        }

        $genderPreference = $record->gender_preference instanceof BackedEnum
            ? $record->gender_preference->value
            : (string) ($record->gender_preference ?? 'any');

        $workersQuery = Worker::query()
            ->with('user')
            ->orderByDesc('trust_score')
            ->orderBy('first_name');

        if (in_array($genderPreference, ['male', 'female'], true)) {
            $workersQuery->where('gender', $genderPreference);
        }

        $workers = $workersQuery->get();

        $acceptedWorkerIds = $record->acceptedWorkerAssignments()
            ->pluck('worker_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $coveredWorkerIds = $workers
            ->filter(static function (Worker $worker) use ($record): bool {
                $selected = (int) $record->preferred_worker_id === (int) $worker->id
                    || ($record->resolvedWorkerScope() === CleaningBooking::WORKER_SCOPE_SPECIFIC
                        && in_array((int) $worker->id, $record->specificWorkerIds(), true));

                return $selected
                    || app(\Modules\Cleaning\Services\CleaningGeographicDispatchService::class)->isWithinRadius($worker, $record);
            })
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $assignmentMode = $record->assignment_mode instanceof BackedEnum
            ? $record->assignment_mode->value
            : $record->assignment_mode;
        $isPreferredWorkerBooking = $assignmentMode === CleaningAssignmentMode::PreferredWorker->value
            || ($assignmentMode === null && $record->preferred_worker_id !== null && max(1, (int) ($record->number_of_workers ?? 1)) === 1);

        $options = [];

        foreach ($workers as $worker) {
            $issues = self::workerEligibilityIssues(
                record: $record,
                worker: $worker,
                acceptedWorkerIds: $acceptedWorkerIds,
                coveredWorkerIds: $coveredWorkerIds,
                genderPreference: $genderPreference,
                isPreferredWorkerBooking: $isPreferredWorkerBooking,
            );

            $label = self::workerLabel($worker);

            if ($issues === []) {
                $options[(string) $worker->id] = $label.' — متاح';

                continue;
            }

            $options['disabled:'.$worker->id] = $label.' — غير قابل للاختيار: '.implode('، ', $issues);
        }

        return $options;
    }

    /**
     * @param  array<int, int>  $acceptedWorkerIds
     * @param  array<int, int>|null  $coveredWorkerIds
     * @return array<int, string>
     */
    private static function workerEligibilityIssues(
        CleaningBooking $record,
        Worker $worker,
        array $acceptedWorkerIds,
        ?array $coveredWorkerIds,
        string $genderPreference,
        bool $isPreferredWorkerBooking,
    ): array {
        $issues = [];
        if ($record->excludesWorker((int) $worker->id)) {
            $issues[] = 'العامل مستبعد من هذا الطلب';
        }

        if (! (bool) $worker->is_active) {
            $issues[] = 'العامل غير نشط';
        }

        if ((bool) $worker->is_suspended) {
            $issues[] = 'العامل موقوف';
        }

        if ($worker->security_deposit_status !== null && (string) $worker->security_deposit_status !== 'active') {
            $issues[] = 'الحساب المالي للعامل مقيّد';
        }

        if ($worker->user === null || ! (bool) $worker->user->is_active) {
            $issues[] = 'حساب المستخدم غير نشط';
        }

        if (in_array($genderPreference, ['male', 'female'], true) && $worker->gender !== $genderPreference) {
            $issues[] = 'الجنس لا يطابق متطلبات الحجز';
        }

        if ($coveredWorkerIds !== null && ! in_array((int) $worker->id, $coveredWorkerIds, true)) {
            $issues[] = 'العامل خارج نطاق المسافة الحالي للطلب';
        }

        if (in_array((int) $worker->id, $acceptedWorkerIds, true)) {
            $issues[] = 'مضاف مسبقاً إلى هذا الحجز';
        }

        if (
            $isPreferredWorkerBooking
            && $record->preferred_worker_id !== null
            && (int) $record->preferred_worker_id !== (int) $worker->id
        ) {
            $issues[] = 'الحجز مخصص لعامل آخر';
        }

        return array_values(array_unique($issues));
    }

    private static function acceptedWorkerOptions(?CleaningBooking $record): array
    {
        if ($record === null) {
            return [];
        }

        $assignments = $record->relationLoaded('workerAssignments')
            ? $record->workerAssignments
            : $record->workerAssignments()->with('worker.user')->get();

        $options = $assignments
            ->filter(static fn ($assignment): bool => in_array(
                (string) ($assignment->status?->value ?? $assignment->status),
                CleaningBookingWorkerAssignmentStatus::acceptedValues(),
                true,
            ))
            ->mapWithKeys(fn ($assignment): array => [(int) $assignment->worker_id => self::workerLabel($assignment->worker)])
            ->all();

        if ($options === [] && $record->worker_id !== null && max(1, (int) ($record->number_of_workers ?? 1)) <= 1) {
            $worker = Worker::query()->with('user')->find($record->worker_id);
            if ($worker instanceof Worker) {
                $options[$worker->id] = self::workerLabel($worker);
            }
        }

        return $options;
    }

    private static function workerLabel(Worker $worker): string
    {
        $gender = match ($worker->gender) {
            'male' => 'ذكر',
            'female' => 'أنثى',
            default => 'غير محدد',
        };

        return mb_trim(($worker->first_name ?: $worker->user?->name ?: '-').' ('.($worker->user?->phone ?: '-').') - '.$gender);
    }

    private static function workerAssignmentErrorMessage(string $message): string
    {
        return match ($message) {
            'Booking gender preference does not match worker profile.' => 'جنس العامل لا يطابق تفضيل الحجز. اختر عاملاً من الجنس المطلوب.',
            'Customer location coordinates are required before accepting bookings.' => 'إحداثيات موقع العميل غير مكتملة في الحجز. حدّث موقع الحجز ثم أعد المحاولة.',
            'Worker is not eligible to accept new requests.' => 'العامل غير مؤهل لاستقبال طلبات جديدة بسبب حالة الحساب أو التأمين.',
            'Worker user account is inactive.' => 'حساب المستخدم المرتبط بالعامل غير نشط.',
            'Worker is not available at booking schedule.' => 'العامل غير متاح في تاريخ ووقت الحجز المحدد.',
            'Worker does not cover booking neighborhood.' => 'العامل لا يغطي الحي المحدد لهذا الحجز.',
            'Worker has already accepted this booking.' => 'العامل مضاف إلى هذا الحجز مسبقاً.',
            'Booking already has the required number of workers.' => 'اكتمل العدد المطلوب من العاملين لهذا الحجز.',
            'Booking is reserved for a different preferred worker.' => 'الحجز محجوز لعامل مفضل آخر.',
            'Booking cannot be accepted in current status.' => 'لا يمكن إضافة عامل في الحالة الحالية للحجز.',
            default => 'تعذر إضافة العامل بسبب عدم استيفاء شروط الحجز. راجع بيانات العامل والحجز ثم أعد المحاولة.',
        };
    }

    private static function headerLabel(string $label, string $description): HtmlString
    {
        return new HtmlString(
            '<span title="'.e($description).'">'.e($label).'</span>',
        );
    }
}
