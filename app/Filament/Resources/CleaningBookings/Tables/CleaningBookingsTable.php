<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Tables;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Models\Worker;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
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
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningBookingTeamService;
use Modules\Cleaning\Services\CleaningBookingAdminPricingService;
use Modules\Cleaning\Services\CleaningLifecycleNotificationService;
use Modules\User\Services\UserCleaningOrderEstimationService;
use Throwable;

final class CleaningBookingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->searchPlaceholder('ابحث برقم الحجز أو اسم العميل')
            ->columns([
                TextColumn::make('booking_number')
                    ->label(self::headerLabel('رقم الحجز', 'المعرّف الفريد للحجز.'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(self::headerLabel('الحالة', 'الحالة الحالية للحجز.'))
                    ->badge()
                    ->color(fn ($state): string => self::statusColor($state))
                    ->formatStateUsing(fn ($state): string => self::statusLabel($state)),
                TextColumn::make('booking_kind')
                    ->label(self::headerLabel('نوع الحجز', 'يميز بين تنظيف عادي، تنظيف عميق، وطلب مساعدة مناسبة.'))
                    ->getStateUsing(fn (CleaningBooking $record): string => $record->dashboardKindLabel())
                    ->badge()
                    ->color(fn (CleaningBooking $record): string => $record->dashboardKindColor()),
                TextColumn::make('cancelled_by_role')
                    ->label(self::headerLabel('مصدر الإلغاء', 'يوضح الجهة التي ألغت الحجز.'))
                    ->badge()
                    ->color(fn ($state): string => self::cancellationSourceColor($state))
                    ->formatStateUsing(fn ($state): string => self::cancellationSourceLabel($state))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('customer.name')
                    ->label(self::headerLabel('العميل', 'العميل الذي طلب الخدمة.'))
                    ->searchable(),
                TextColumn::make('assigned_workers')
                    ->label(self::headerLabel('العاملون المستلمون', 'جميع العاملين الذين قبلوا أو استلموا هذا الحجز.'))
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
                    ->getStateUsing(fn (CleaningBooking $record): string => (
                        rtrim(rtrim(number_format(max(0.0, (float) ($record->estimated_hours ?: $record->total_hours ?: 0)), 2, '.', ''), '0'), '.')
                    ).' ساعة')
                    ->badge()
                    ->color('info'),
                TextColumn::make('accepted_workers')
                    ->label(self::headerLabel('الفريق', 'عدد العاملين الذين تم تأكيدهم من العدد المطلوب.'))
                    ->getStateUsing(fn (CleaningBooking $record): string => sprintf('%d من %d', $record->acceptedWorkerCount(), max(1, (int) ($record->number_of_workers ?? 1))))
                    ->badge()
                    ->color(fn (CleaningBooking $record): string => $record->isTeamFulfilled() ? 'success' : ($record->acceptedWorkerCount() > 0 ? 'warning' : 'gray')),
                TextColumn::make('remaining_workers')
                    ->label(self::headerLabel('العاملون المتبقون', 'العدد المتبقي لإكمال الفريق.'))
                    ->getStateUsing(fn (CleaningBooking $record): int => $record->remainingWorkerCount())
                    ->badge()
                    ->color(fn (CleaningBooking $record): string => $record->remainingWorkerCount() > 0 ? 'warning' : 'success')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('property_details.event_type')
                    ->label(self::headerLabel('نوع المناسبة', 'نوع المناسبة في طلبات مساعدة المناسبات.'))
                    ->formatStateUsing(fn (?string $state): string => self::eventTypeLabel($state))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('scheduled_date')
                    ->label(self::headerLabel('موعد الخدمة', 'التاريخ والوقت بتوقيت سوريا - حلب.'))
                    ->getStateUsing(fn (CleaningBooking $record): string => self::appointmentLabel($record))
                    ->tooltip('بتوقيت سوريا - حلب')
                    ->wrap()
                    ->sortable(),
                TextColumn::make('scheduled_time')
                    ->label(self::headerLabel('الوقت', 'وقت بداية الخدمة بتوقيت سوريا - حلب.'))
                    ->formatStateUsing(fn ($state): string => self::time($state))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('room_coverage')
                    ->label(self::headerLabel('تغطية الغرف', 'عدد الغرف المخصصة من إجمالي الغرف، ولا ينطبق على المناسبات.'))
                    ->getStateUsing(fn (CleaningBooking $record): string => self::roomCoverageLabel($record))
                    ->badge()
                    ->color(fn (CleaningBooking $record): string => self::roomCoverageColor($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_price')
                    ->label(self::headerLabel('الإجمالي', 'المبلغ الإجمالي بأرقام صحيحة.'))
                    ->formatStateUsing(fn ($state): string => self::money($state))
                    ->weight(FontWeight::Bold)
                    ->color('success')
                    ->tooltip(fn (CleaningBooking $record): string => self::priceFormula($record))
                    ->sortable(),
                TextColumn::make('worker_payout')
                    ->label(self::headerLabel('مستحقات العامل', 'إجمالي المستحقات المحسوبة للعاملين.'))
                    ->getStateUsing(fn (CleaningBooking $record): float => self::workerPayoutAmount($record))
                    ->formatStateUsing(fn ($state): string => self::money($state))
                    ->weight(FontWeight::Bold)
                    ->color('info')
                    ->tooltip(fn (CleaningBooking $record): string => self::workerPayoutFormula($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('disputes_count')
                    ->getStateUsing(fn (CleaningBooking $record): int => (int) ($record->disputes_count ?? 0))
                    ->label(self::headerLabel('عدد النزاعات', 'عدد النزاعات المرتبطة بالحجز.'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with([
                    'customer',
                    'worker.user',
                    'preferredWorker.user',
                    'rooms.assignedWorker.user',
                    'rooms.plannedPreferredWorker.user',
                    'workerAssignments.worker.user',
                ])
                ->withCount([
                    'disputes',
                    'rooms',
                    'acceptedWorkerAssignments',
                    'rooms as assigned_rooms_count' => fn (Builder $roomsQuery): Builder => $roomsQuery->whereNotNull('assigned_worker_id'),
                    'rooms as unassigned_rooms_count' => fn (Builder $roomsQuery): Builder => $roomsQuery->whereNull('assigned_worker_id'),
                ]))
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(collect(CleaningBookingStatus::cases())->mapWithKeys(fn (CleaningBookingStatus $case): array => [$case->value => $case->label()])->all()),
                Filter::make('has_dispute')
                    ->label('لديه نزاع')
                    ->query(fn (Builder $query): Builder => $query->whereHas('disputes')),
                Filter::make('scheduled_today')
                    ->label('حجوزات اليوم')
                    ->query(fn (Builder $query): Builder => $query->whereDate(
                        'scheduled_date',
                        now((string) config('app.dashboard_timezone', 'Asia/Damascus'))->toDateString(),
                    )),
                Filter::make('partial_team')
                    ->label('يحتاج إكمال الفريق')
                    ->query(fn (Builder $query): Builder => $query
                        ->where('status', CleaningBookingStatus::Pending->value)),
                SelectFilter::make('property_type')
                    ->label('نوع الخدمة')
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
                            && ! (method_exists($record, 'sessions') && $record->sessions()->exists())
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
                                $updated = app(CleaningBookingAdminPricingService::class)->setRoomQuantity(
                                    $record,
                                    (string) $data['room_type'],
                                    (string) $data['room_size'],
                                    (int) $data['quantity'],
                                );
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
                            && ! (method_exists($record, 'sessions') && $record->sessions()->exists())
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
                                $updated = app(CleaningBookingAdminPricingService::class)->setBasePrice(
                                    $record,
                                    (float) $data['base_price'],
                                );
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
                        ->visible(fn (CleaningBooking $record): bool => in_array($record->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)
                            && $record->acceptedWorkerCount() < max(1, (int) ($record->number_of_workers ?? 1)))
                        ->modalHeading('إضافة عامل')
                        ->modalDescription(fn (CleaningBooking $record): ?string => $record->specificWorkerIds() !== [] || $record->preferred_worker_id !== null
                            ? 'لإضافة عامل من خارج القائمة المحددة، استخدم استبدال عامل واختر العامل غير المتاح.'
                            : null)
                        ->form([
                            self::workerAssignmentSelect('worker_id', 'العامل'),
                            CheckboxList::make('room_ids')
                                ->label('الغرف')
                                ->options(fn (?CleaningBooking $record): array => self::roomOptions($record))
                                ->disableOptionWhen(fn (mixed $value): bool => str_starts_with((string) $value, 'disabled:'))
                                ->columns(2)
                                ->visible(fn (?CleaningBooking $record): bool => $record !== null
                                    && ! self::isEventAssistance($record)
                                    && (int) ($record->rooms_count ?? $record->rooms()->count()) > 0),
                        ])
                        ->action(function (CleaningBooking $record, array $data): void {
                            $fromStatus = $record->status instanceof BackedEnum
                                ? (string) $record->status->value
                                : (string) $record->status;

                            try {
                                $worker = Worker::query()->with('user')->findOrFail((int) $data['worker_id']);
                                self::assertDashboardWorkerEligibility($record, $worker);
                                $roomIds = array_values(array_filter(array_map('intval', (array) ($data['room_ids'] ?? []))));
                                $updated = app(CleaningBookingTeamService::class)->acceptWorker(
                                    $record->fresh(['rooms.assignedWorker.user', 'workerAssignments.worker.user']),
                                    $worker,
                                    $roomIds !== [] ? $roomIds : null,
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
                        ->visible(fn (CleaningBooking $record): bool => in_array($record->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true) && $record->acceptedWorkerCount() > 0)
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
                            $worker = Worker::query()->with('user')->findOrFail((int) $data['worker_id']);
                            $updated = app(CleaningBookingTeamService::class)->rejectWorker(
                                $record->fresh(['rooms.assignedWorker.user', 'workerAssignments.worker.user']),
                                $worker,
                                filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                                false, // Administrative removal is not a worker withdrawal.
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
                        ) && ($record->acceptedWorkerCount() > 0 || $record->specificWorkerIds() !== [] || $record->preferred_worker_id !== null))
                        ->modalHeading('استبدال عامل ضمن الفريق')
                        ->modalDescription('اختر عاملاً محدداً أو معيناً ولو لم يقبل الطلب بعد. تُنقل غرفه إلى البديل، ولا يُحذف العامل الحالي إذا فشل الاستبدال.')
                        ->form([
                            Select::make('outgoing_worker_id')
                                ->label('العامل الحالي أو المحدد')
                                ->options(fn (?CleaningBooking $record): array => self::replaceableWorkerOptions($record))
                                ->searchable()
                                ->required(),
                            self::workerAssignmentSelect('incoming_worker_id', 'العامل البديل'),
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
                    Action::make('assign_rooms')
                        ->label('تعيين الغرف')
                        ->icon('heroicon-o-squares-plus')
                        ->color('primary')
                        ->visible(fn (CleaningBooking $record): bool => ! self::isEventAssistance($record)
                            && in_array($record->status, [CleaningBookingStatus::Pending, CleaningBookingStatus::WorkerAssigned], true)
                            && $record->acceptedWorkerCount() > 0
                            && (int) ($record->rooms_count ?? 0) > 0)
                        ->modalHeading('تعيين الغرف')
                        ->form([
                            Select::make('worker_id')
                                ->label('العامل المقبول')
                                ->options(fn (?CleaningBooking $record): array => self::acceptedWorkerOptions($record))
                                ->searchable()
                                ->required(),
                            CheckboxList::make('room_ids')
                                ->label('الغرف')
                                ->options(fn (?CleaningBooking $record): array => self::roomOptions($record))
                                ->disableOptionWhen(fn (mixed $value): bool => str_starts_with((string) $value, 'disabled:'))
                                ->columns(2)
                                ->required(),
                        ])
                        ->action(function (CleaningBooking $record, array $data): void {
                            $workerId = (int) $data['worker_id'];
                            $roomIds = array_values(array_filter(array_map('intval', (array) ($data['room_ids'] ?? []))));

                            app(CleaningBookingTeamService::class)->assignRoomsFromCustomer(
                                $record->fresh(['rooms.assignedWorker.user', 'workerAssignments.worker.user']),
                                array_map(static fn (int $roomId): array => ['roomId' => $roomId, 'workerId' => $workerId], $roomIds),
                            );

                            Notification::make()->title('تم تعيين الغرف')->success()->send();
                        }),
                    Action::make('cancel_booking')
                        ->label('إلغاء الحجز')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (CleaningBooking $record): bool => ! in_array($record->status, [
                            CleaningBookingStatus::Completed,
                            CleaningBookingStatus::Cancelled,
                            CleaningBookingStatus::UnderDispute,
                        ], true))
                        ->requiresConfirmation()
                        ->modalHeading('إلغاء الحجز')
                        ->modalDescription('سيتم إلغاء الحجز وإرسال إشعار للعميل بأن الحجز تم إلغاؤه من قبل الإدارة.')
                        ->form([
                            Textarea::make('reason')
                                ->label('سبب الإلغاء')
                                ->required()
                                ->maxLength(1000),
                        ])
                        ->action(function (CleaningBooking $record, array $data): void {
                            $fromStatus = $record->status instanceof BackedEnum
                                ? (string) $record->status->value
                                : (string) $record->status;

                            $cancelled = DB::transaction(function () use ($record, $data): CleaningBooking {
                                $booking = CleaningBooking::query()
                                    ->whereKey($record->getKey())
                                    ->lockForUpdate()
                                    ->firstOrFail();

                                if (in_array($booking->status, [
                                    CleaningBookingStatus::Completed,
                                    CleaningBookingStatus::Cancelled,
                                    CleaningBookingStatus::UnderDispute,
                                ], true)) {
                                    return $booking;
                                }

                                $booking->forceFill([
                                    'status' => CleaningBookingStatus::Cancelled,
                                    'cancelled_at' => now(),
                                    'cancellation_reason' => mb_trim((string) $data['reason']),
                                    'cancelled_by_role' => 'admin',
                                    'cancellation_fee' => 0,
                                ])->save();

                                return $booking->fresh();
                            });

                            if ($cancelled->status !== CleaningBookingStatus::Cancelled) {
                                Notification::make()
                                    ->title('تعذر إلغاء الحجز في حالته الحالية')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            app(CleaningLifecycleNotificationService::class)->notifyCustomer(
                                booking: $cancelled,
                                canonicalType: 'cleaning.booking.admin_cancelled',
                                action: 'admin_cancelled',
                                actorRole: 'admin',
                                fromStatus: $fromStatus,
                                occurredAt: $cancelled->cancelled_at?->toIso8601String(),
                                extraData: [
                                    'cancellationReason' => $cancelled->cancellation_reason,
                                    'cancellation_reason' => $cancelled->cancellation_reason,
                                ],
                            );

                            $record->setRawAttributes($cancelled->getAttributes(), true);

                            Notification::make()
                                ->title('تم إلغاء الحجز بنجاح')
                                ->success()
                                ->send();
                        }),
                    EditAction::make()
                        ->label('تعديل كامل الحجز')
                        ->visible(fn (CleaningBooking $record): bool => CleaningBookingResource::canEdit($record)),
                ])
                    ->label('إدارة')
                    ->icon('heroicon-o-ellipsis-horizontal'),
                ViewAction::make()->label('عرض التفاصيل'),
            ]);
    }

    private static function assertDashboardWorkerEligibility(CleaningBooking $booking, Worker $worker): void
    {
        if ($worker->user === null || ! (bool) $worker->user->is_active) {
            throw new InvalidArgumentException('Worker user account is inactive.');
        }

        if (app(\Modules\Cleaning\Services\WorkerBookingScheduleConflictService::class)->hasConflict($worker, $booking)) {
            throw new InvalidArgumentException('Worker is not available at booking schedule.');
        }

        if (
            $booking->neighborhood_id !== null
            && ! Worker::query()
                ->whereKey($worker->id)
                ->coversNeighborhood((int) $booking->neighborhood_id)
                ->exists()
        ) {
            throw new InvalidArgumentException('Worker does not cover booking neighborhood.');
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

        $rooms = $record->relationLoaded('rooms')
            ? $record->rooms
            : $record->rooms()->with('plannedPreferredWorker.user')->get();

        foreach ($rooms as $room) {
            $worker = $room->plannedPreferredWorker;
            if ($worker !== null) {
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
            'admin' => 'ألغته الإدارة',
            default => '-',
        };
    }

    private static function cancellationSourceColor(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : $state;

        return match ((string) $value) {
            'customer' => 'danger',
            'worker' => 'warning',
            'admin' => 'info',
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
            return str_replace(['AM', 'PM'], ['ص', 'م'], Carbon::parse((string) $value)->format('h:i A'));
        } catch (Throwable) {
            return (string) $value;
        }
    }

    private static function appointmentLabel(CleaningBooking $record): string
    {
        $date = filled($record->scheduled_date)
            ? Carbon::parse($record->scheduled_date)->format('Y-m-d')
            : '-';

        return $date.' • '.self::time($record->scheduled_time);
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
        return sprintf(
            'الأساسي %s + الإضافات %s + التنقل %s + الإلغاء %s + هامش الإدارة %s = الإجمالي %s',
            self::money($record->base_price),
            self::money($record->addons_total),
            self::money($record->travel_fee),
            self::money($record->cancellation_fee),
            self::money($record->admin_margin_amount),
            self::money($record->total_price),
        );
    }

    private static function roomCoverageLabel(CleaningBooking $record): string
    {
        if (self::isEventAssistance($record)) {
            return 'غير مطبق';
        }

        $totalRooms = max(0, (int) ($record->rooms_count ?? 0));
        if ($totalRooms === 0) {
            return '-';
        }

        $assignedRooms = max(0, (int) ($record->assigned_rooms_count ?? 0));
        $percent = (int) round(($assignedRooms / $totalRooms) * 100);

        return sprintf('%d/%d (%d%%)', $assignedRooms, $totalRooms, $percent);
    }

    private static function roomCoverageColor(CleaningBooking $record): string
    {
        if (self::isEventAssistance($record)) {
            return 'gray';
        }

        if (max(0, (int) ($record->unassigned_rooms_count ?? 0)) === 0) {
            return 'success';
        }

        return $record->acceptedWorkerCount() > 0 ? 'warning' : 'gray';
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

    private static function workerAssignmentSelect(string $name, string $label): Select
    {
        // The booking-specific list is already available when the action opens.
        // Search those labels in the browser rather than making a Livewire
        // request for every keystroke from a nested table-action modal.
        return Select::make($name)
            ->label($label)
            ->options(fn (?CleaningBooking $record): array => self::activeWorkerOptions($record, $name === 'incoming_worker_id'))
            ->disableOptionWhen(fn (mixed $value): bool => str_starts_with((string) $value, 'disabled:'))
            ->searchable()
            ->preload()
            ->dynamicOptions(false)
            ->required();
    }

    private static function activeWorkerOptions(?CleaningBooking $record, bool $forReplacement = false): array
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

        $coveredWorkerIds = null;
        if ($record->neighborhood_id !== null) {
            $coveredWorkerIds = Worker::query()
                ->coversNeighborhood((int) $record->neighborhood_id)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        }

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
                isPreferredWorkerBooking: $isPreferredWorkerBooking && ! $forReplacement,
            );

            $selectedIds = $record->specificWorkerIds();
            if ($forReplacement && (in_array((int) $worker->id, $selectedIds, true)
                || (int) ($record->preferred_worker_id ?? 0) === (int) $worker->id)) {
                $issues[] = 'العامل محدد مسبقاً في هذا الحجز';
            } elseif (! $forReplacement && ! $record->allowsSpecificWorker((int) $worker->id)) {
                $issues[] = 'خارج قائمة العمال المحددين؛ استخدم استبدال عامل';
            }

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

        if ($worker->home_address === null || mb_trim((string) $worker->home_address) === '') {
            $issues[] = 'عنوان نقطة الانطلاق غير مكتمل';
        }

        if ($worker->home_latitude === null || $worker->home_longitude === null) {
            $issues[] = 'إحداثيات نقطة الانطلاق غير مكتملة';
        }

        if (in_array($genderPreference, ['male', 'female'], true) && $worker->gender !== $genderPreference) {
            $issues[] = 'الجنس لا يطابق متطلبات الحجز';
        }

        if ($coveredWorkerIds !== null && ! in_array((int) $worker->id, $coveredWorkerIds, true)) {
            $issues[] = 'لا يغطي حي هذا الحجز';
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

    private static function replaceableWorkerOptions(?CleaningBooking $record): array
    {
        if ($record === null) {
            return [];
        }

        $options = self::acceptedWorkerOptions($record);
        $ids = $record->specificWorkerIds();
        if ($record->preferred_worker_id !== null) {
            $ids[] = (int) $record->preferred_worker_id;
        }

        foreach (Worker::query()->with('user')->whereIn('id', array_unique($ids))->get() as $worker) {
            $options[$worker->id] ??= self::workerLabel($worker).' — محدد ولم يقبل بعد';
        }

        return $options;
    }

    private static function roomOptions(?CleaningBooking $record): array
    {
        if ($record === null || self::isEventAssistance($record)) {
            return [];
        }

        $rooms = $record->relationLoaded('rooms')
            ? $record->rooms
            : $record->rooms()->with('assignedWorker.user')->orderBy('id')->get();

        return $rooms->mapWithKeys(function ($room): array {
            $key = $room->assigned_worker_id !== null
                ? 'disabled:'.(string) $room->id
                : (string) $room->id;

            return [$key => self::roomLabel($room)];
        })->all();
    }

    private static function roomLabel(object $room): string
    {
        $roomType = match (mb_strtolower((string) ($room->room_type ?? ''))) {
            'living_room' => 'غرفة الجلوس',
            'bedroom' => 'غرفة النوم',
            'bathroom' => 'الحمام',
            'corridor' => 'الممر',
            'kitchen' => 'المطبخ',
            'shed' => 'المستودع',
            'balcony' => 'الشرفة',
            'toilet' => 'دورة المياه',
            default => 'غرفة',
        };

        $roomSize = match (mb_strtolower((string) ($room->room_size ?? ''))) {
            'small' => 'صغير',
            'medium' => 'متوسط',
            'large' => 'كبير',
            default => '',
        };

        $roomNumber = null;
        foreach ([(string) ($room->room_key ?? ''), (string) ($room->display_label ?? '')] as $candidate) {
            if (preg_match('/(\\d+)/', $candidate, $matches) === 1) {
                $roomNumber = (int) $matches[1];
                break;
            }
        }

        $parts = [$roomType];

        if ($roomNumber !== null) {
            $parts[] = (string) $roomNumber;
        }

        if ($roomSize !== '') {
            $parts[] = $roomSize;
        }

        $label = implode(' - ', $parts);
        $assignedWorker = $room->assignedWorker?->first_name ?? $room->assignedWorker?->user?->name;

        return filled($assignedWorker) ? sprintf('%s - %s', $assignedWorker, $label) : $label;
    }

    private static function workerLabel(Worker $worker): string
    {
        $gender = match ($worker->gender) {
            'male' => 'ذكر',
            'female' => 'أنثى',
            default => 'غير محدد',
        };

        $names = collect([
            $worker->first_name,
            $worker->user?->name,
        ])
            ->filter(fn (mixed $name): bool => filled($name))
            ->map(fn (mixed $name): string => mb_trim((string) $name))
            ->unique()
            ->implode(' / ');

        return mb_trim(($names !== '' ? $names : '-').' ('.($worker->user?->phone ?: '-').') - '.$gender);
    }

    private static function workerAssignmentErrorMessage(string $message): string
    {
        return match ($message) {
            'Booking gender preference does not match worker profile.' => 'جنس العامل لا يطابق تفضيل الحجز. اختر عاملاً من الجنس المطلوب.',
            'Worker home location is required before accepting bookings.' => 'عنوان منزل العامل وإحداثياته غير مكتملة. حدّث بيانات موقع العامل ثم أعد المحاولة.',
            'Customer location coordinates are required before accepting bookings.' => 'إحداثيات موقع العميل غير مكتملة في الحجز. حدّث موقع الحجز ثم أعد المحاولة.',
            'Worker is not eligible to accept new requests.' => 'العامل غير مؤهل لاستقبال طلبات جديدة بسبب حالة الحساب أو التأمين.',
            'Worker user account is inactive.' => 'حساب المستخدم المرتبط بالعامل غير نشط.',
            'Worker is not available at booking schedule.' => 'العامل غير متاح في تاريخ ووقت الحجز المحدد.',
            'Worker does not cover booking neighborhood.' => 'العامل لا يغطي الحي المحدد لهذا الحجز.',
            'Worker has already accepted this booking.' => 'العامل مضاف إلى هذا الحجز مسبقاً.',
            'Booking already has the required number of workers.' => 'اكتمل العدد المطلوب من العاملين لهذا الحجز.',
            'Booking is reserved for a different preferred worker.' => 'الحجز محجوز لعامل مفضل آخر. استخدم استبدال عامل.',
            'Booking is reserved for selected workers or the offer has expired.' => 'الحجز خاص بعمال محددين، أو انتهت مهلة القبول، أو سبق للعامل رفضه. استخدم استبدال عامل إذا كانت المهلة لا تزال سارية.',
            'The outgoing worker is not selected or assigned to this booking.' => 'العامل الحالي ليس محدداً أو معيناً في هذا الحجز.',
            'The replacement worker is already selected or assigned to this booking.' => 'العامل البديل محدد أو معين مسبقاً في هذا الحجز.',
            'One or more rooms do not belong to this booking.' => 'بعض الغرف المحددة لا تتبع هذا الحجز.',
            'One or more rooms are already assigned to another worker.' => 'بعض الغرف المحددة معينة لعامل آخر.',
            'The available deposit or remaining allowance does not cover this booking platform commission.' => 'الرصيد أو حد السماح المتبقي للعامل لا يغطي عمولة هذا الحجز.',
            'Platform commission cannot be calculated for this worker and booking.' => 'تعذر حساب عمولة العامل لهذا الحجز.',
            'The worker allowance limit has been exhausted.' => 'استنفد العامل حد السماح المالي.',
            'Booking cannot be accepted in current status.' => 'لا يمكن إضافة عامل في الحالة الحالية للحجز.',
            default => 'تعذر إضافة العامل بسبب عدم استيفاء شروط الحجز. راجع بيانات العامل والحجز ثم أعد المحاولة.',
        };
    }

    private static function headerLabel(string $label, string $description): HtmlString
    {
        return new HtmlString(
            '<span title="'.e($description).'" style="font-weight:600;">'.e($label).'</span>',
        );
    }
}
