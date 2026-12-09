<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningWorkers\Tables;

use App\Filament\Support\AdminBooleanStatus;
use App\Enums\UserModuleType;
use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\WorkerResource;
use App\Filament\Resources\Workers\Tables\WorkersTable;
use App\Filament\Resources\Workers\Support\WorkerDashboardData as Data;
use App\Filament\Resources\Workers\Support\WorkerDashboardHistory as History;
use App\Filament\Resources\Workers\Support\WorkerGpsIndicator;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Enums\WorkerCustomerRatingType;
use App\Filament\Resources\CleaningWorkers\Support\WorkerDepositActions;
use App\Filament\Resources\SystemUsers\Support\ResetAccountPasswordAction;
use App\Filament\Resources\Workers\Support\WorkerSuspensionActions;
use App\Filament\Support\ArabicDashboardLabels;
use App\Models\Worker;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Services\WorkerFinancialAccountStatusService;
use Modules\Cleaning\Services\SupervisedTeamService;

final class CleaningWorkersTable
{
    public static function configure(Table $table, bool $unified = false): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => WorkerGpsIndicator::withHealth($query))
            ->poll(WorkerGpsIndicator::canView() ? '60s' : null)
            ->searchPlaceholder('ابحث باسم العامل، المستخدم، رقم الهاتف أو الحي')
            ->columns([
                TextColumn::make('id')->label(__('cleaning_admin.workers.fields.id'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('first_name')->label(__('cleaning_admin.worker_workspace.name'))
                    ->state(fn (Worker $record): string => $record->user?->name ?: $record->first_name ?: '—')
                    ->formatStateUsing(fn (string $state, Worker $record) => WorkerGpsIndicator::name($record, $state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q
                        ->where('first_name', 'like', '%'.$search.'%')->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', '%'.$search.'%'))))
                    ->wrap(),
                TextColumn::make('user.name')->label(__('cleaning_admin.workers.fields.user_name'))->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('user.phone')->label(__('cleaning_admin.workers.fields.phone'))->searchable()->copyable()
                    ->extraAttributes(['class' => 'fi-phone-ltr', 'dir' => 'ltr', 'style' => 'unicode-bidi:isolate;text-align:left']),
                ...($unified ? [
                    TextColumn::make('birthday')->label(__('cleaning_admin.workers.fields.birthday'))->date('Y-m-d')->sortable()->toggleable(isToggledHiddenByDefault: true),
                    TextColumn::make('bio')->label(__('cleaning_admin.workers.fields.bio'))->limit(35)->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                TextColumn::make('gender')
                    ->label(__('cleaning_admin.workers.fields.gender'))
                    ->formatStateUsing(fn (?string $state): string => self::genderLabel($state))
                    ->badge()
                    ->color(fn (?string $state): string => self::genderColor($state))
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('preferred_work_types')
                    ->label(__('cleaning_admin.worker_workspace.services'))
                    ->state(fn (Worker $record): array => Data::services($record))->badge()
                    ->tooltip(fn (Worker $record): ?string => $record->preferred_work_types === null ? __('cleaning_admin.worker_workspace.default_services') : null)
                    ->wrap(),
                TextColumn::make('account_status')
                    ->label(__('cleaning_admin.worker_workspace.account_state'))
                    ->state(fn (Worker $record): string => Data::accountStatus($record))
                    ->formatStateUsing(fn (string $state): string => __('cleaning_admin.worker_workspace.account.'.$state))
                    ->badge()->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('dispatch_readiness')
                    ->label(__('cleaning_admin.worker_workspace.dispatch'))
                    ->state(fn (Worker $record): ?string => ! $unified || self::isCleaning($record) ? Data::dispatchReason($record) : null)
                    ->formatStateUsing(fn (string $state): string => __('cleaning_admin.worker_workspace.reasons.'.$state))
                    ->badge()->color(fn (?string $state): string => $state === 'eligible' ? 'success' : 'warning')
                    ->tooltip(__('cleaning_admin.worker_workspace.dispatch_note')),
                TextColumn::make('trust_score')->label(__('cleaning_admin.workers.fields.trust_score'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('average_rating')
                    ->label(__('cleaning_admin.workers.fields.average_rating'))
                    ->state(fn (Worker $record): ?float => Data::rating($record))
                    ->formatStateUsing(fn (mixed $state): string => number_format((float) $state, 1).' / 5')
                    ->description(fn (Worker $record): string => __('cleaning_admin.worker_workspace.rating_count', ['count' => Data::ratingCount($record)]))
                    ->placeholder(__('cleaning_admin.worker_workspace.unrated'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        \App\Models\WorkerCustomerRating::query()->selectRaw('AVG(rating)')
                            ->whereColumn('worker_id', 'workers.id')->where('rating_type', WorkerCustomerRatingType::CustomerToWorker->value)
                            ->whereBetween('rating', [1, 5]), $direction))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('completed_work_records')->label(__('cleaning_admin.worker_workspace.completed_records'))
                    ->state(fn (Worker $record): int => History::completedCount($record))
                    ->visible(fn (): bool => CleaningBookingResource::canViewAny())->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_completed_jobs')->label(__('cleaning_admin.worker_workspace.stored_completed'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deposit.current_balance')
                    ->label('رصيد الإيداع')
                    ->getStateUsing(fn (Worker $record): mixed => ! $unified || self::isCleaning($record) ? ($record->deposit?->current_balance ?? 0) : null)
                    ->formatStateUsing(fn ($state): string => ArabicDashboardLabels::money(max(0, (float) ($state ?? 0))))
                    ->alignEnd()
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deposit.debt_balance')
                    ->label('المديونية الحالية')
                    ->getStateUsing(fn (Worker $record): mixed => ! $unified || self::isCleaning($record) ? ($record->deposit?->debt_balance ?? 0) : null)
                    ->formatStateUsing(fn ($state): string => ArabicDashboardLabels::money(max(0, (float) ($state ?? 0))))
                    ->badge()
                    ->color(fn ($state): string => (float) ($state ?? 0) > 0 ? 'danger' : 'success')
                    ->alignEnd()
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deposit.max_negative_balance')
                    ->label('حد السماح للعامل')
                    ->getStateUsing(fn (Worker $record): mixed => ! $unified || self::isCleaning($record) ? ($record->deposit?->max_negative_balance ?? 0) : null)
                    ->formatStateUsing(fn ($state): string => ArabicDashboardLabels::money(max(0, (float) ($state ?? 0))))
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('remaining_debt_capacity')
                    ->label(__('cleaning_admin.worker_workspace.remaining_allowance'))
                    ->state(fn (Worker $record): ?float => ! $unified || self::isCleaning($record) ? self::capacity($record)['remainingDebtCapacity'] : null)
                    ->formatStateUsing(fn ($state): string => ArabicDashboardLabels::money($state))
                    ->badge()
                    ->color(fn (float $state): string => $state > 0 ? 'success' : 'danger')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('available_commission_capacity')
                    ->label(__('cleaning_admin.worker_workspace.commission_capacity'))
                    ->state(fn (Worker $record): ?float => ! $unified || self::isCleaning($record) ? self::capacity($record)['availableCommissionCapacity'] : null)
                    ->formatStateUsing(fn ($state): string => ArabicDashboardLabels::money($state))
                    ->badge()
                    ->color(fn (float $state): string => $state > 0 ? 'success' : 'danger')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('financial_account_status')
                    ->label(__('cleaning_admin.worker_workspace.funding_state'))
                    ->state(fn (Worker $record): ?string => ! $unified || self::isCleaning($record) ? Data::fundingStatus($record) : null)
                    ->formatStateUsing(fn (?string $state): string => self::depositStatusLabel($state))
                    ->badge()
                    ->color(fn (?string $state): string => self::depositStatusColor($state))
                    ->toggleable(),
                AdminBooleanStatus::column('is_suspended')
                    ->label(__('cleaning_admin.workers.fields.suspended'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('preferred_work_types')
                    ->label(__('cleaning_admin.worker_workspace.services'))->options(Data::workTypes())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? Data::matching($query, fn (Worker $worker): bool => in_array($data['value'], $worker->preferredWorkTypes(), true)) : $query),
                SelectFilter::make('dispatch_readiness')
                    ->label(__('cleaning_admin.worker_workspace.dispatch'))
                    ->options(['eligible' => __('cleaning_admin.worker_workspace.reasons.eligible'), 'restricted' => __('cleaning_admin.worker_workspace.restricted')])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? Data::matching($unified ? self::cleaningScope($query) : $query,
                            fn (Worker $worker): bool => (Data::dispatchReason($worker) === 'eligible') === ($data['value'] === 'eligible')) : $query),
                SelectFilter::make('gender')
                    ->label(__('cleaning_admin.workers.fields.gender'))
                    ->options([
                        'male' => __('cleaning_admin.workers.gender_options.male'),
                        'female' => __('cleaning_admin.workers.gender_options.female'),
                    ]),
                TernaryFilter::make('is_suspended')->label(__('cleaning_admin.workers.fields.suspended')),
                SelectFilter::make('financial_account_status')
                    ->label(__('cleaning_admin.worker_workspace.funding_state'))
                    ->options([
                        'active' => __('cleaning_admin.worker_workspace.funding.active'),
                        'insufficient_balance' => __('cleaning_admin.worker_workspace.funding.insufficient_balance'),
                        'inactive' => __('cleaning_admin.worker_workspace.funding.inactive'),
                    ])
                    ->query(function (Builder $query, array $data) use ($unified): Builder {
                        $status = $data['value'] ?? null;

                        return is_string($status)
                            ? self::applyFinancialStatusFilter($unified ? self::cleaningScope($query) : $query, $status)
                            : $query;
                    }),
                TernaryFilter::make('financially_blocked')
                    ->label('الحالة المالية')
                    ->placeholder('جميع العاملين')
                    ->trueLabel('محجوب مالياً')
                    ->falseLabel('غير محجوب مالياً')
                    ->queries(
                        true: fn (Builder $query): Builder => self::applyFinancialBlockFilter($unified ? self::cleaningScope($query) : $query, true),
                        false: fn (Builder $query): Builder => self::applyFinancialBlockFilter($unified ? self::cleaningScope($query) : $query, false),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                TernaryFilter::make('has_debt')
                    ->label('المديونية')
                    ->placeholder('جميع العاملين')
                    ->trueLabel('لديه مديونية')
                    ->falseLabel('لا توجد مديونية')
                    ->queries(
                        true: fn (Builder $query): Builder => ($unified ? self::cleaningScope($query) : $query)->whereHas(
                            'deposit',
                            fn (Builder $deposit): Builder => $deposit->where('debt_balance', '>', 0),
                        ),
                        false: fn (Builder $query): Builder => ($unified ? self::cleaningScope($query) : $query)->where(function (Builder $workerQuery): void {
                            $workerQuery
                                ->whereDoesntHave('deposit')
                                ->orWhereHas('deposit', fn (Builder $deposit): Builder => $deposit
                                    ->where(function (Builder $debtQuery): void {
                                        $debtQuery
                                            ->whereNull('debt_balance')
                                            ->orWhere('debt_balance', '<=', 0);
                                    }));
                        }),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                TernaryFilter::make('has_reserved_active_commission')
                    ->label('العمولات المحجوزة للطلبات النشطة')
                    ->placeholder('جميع العاملين')
                    ->trueLabel('لديه عمولات محجوزة')
                    ->falseLabel('لا توجد عمولات محجوزة')
                    ->queries(
                        true: fn (Builder $query): Builder => self::applyReservedActiveCommissionFilter($unified ? self::cleaningScope($query) : $query, true),
                        false: fn (Builder $query): Builder => self::applyReservedActiveCommissionFilter($unified ? self::cleaningScope($query) : $query, false),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->persistFiltersInSession()
            ->recordActions([
                ViewAction::make()->label('عرض')
                    ->url(fn (Worker $record): string => $unified
                        ? WorkerResource::getUrl('view', ['record' => $record])
                        : CleaningWorkerResource::getUrl('view', ['record' => $record])),
                ...WorkerSuspensionActions::make(),
                ...($unified ? WorkersTable::complianceActions() : []),
                ResetAccountPasswordAction::make(),
                EditAction::make()->label('تعديل')
                    ->url(fn (Worker $record): string => $unified
                        ? WorkerResource::getUrl('edit', ['record' => $record])
                        : CleaningWorkerResource::getUrl('edit', ['record' => $record])),
                ...WorkerDepositActions::make($unified ? fn (Worker $record): bool => self::isCleaning($record)
                    && CleaningWorkerResource::canView($record) && CleaningWorkerResource::canEdit($record)
                    && WorkerResource::canEdit($record) : null),
            ]);
    }

    private static function isCleaning(Worker $worker): bool
    {
        // Legacy Worker rows with no module marker are workers too. Do not
        // grant financial actions to a conflicting supervisor/other-app identity.
        return $worker->user !== null
            && in_array($worker->user->module_type, [null, UserModuleType::CleaningWorker], true)
            && ! $worker->user->hasRole(SupervisedTeamService::ROLE);
    }

    private static function cleaningScope(Builder $query): Builder
    {
        return $query->whereHas('user', fn (Builder $user): Builder => $user
            ->where(fn (Builder $type): Builder => $type->whereNull('module_type')->orWhere('module_type', UserModuleType::CleaningWorker->value))
            ->whereDoesntHave('roles', fn (Builder $role): Builder => $role->where('name', SupervisedTeamService::ROLE)));
    }

    public static function quickCondition(Builder $query, string $condition): Builder
    {
        return match ($condition) {
            'financially_blocked' => self::applyFinancialBlockFilter(self::cleaningScope($query), true),
            'debt' => self::cleaningScope($query)->whereHas('deposit', fn (Builder $deposit): Builder => $deposit->where('debt_balance', '>', 0)),
            'suspended', 'active', 'inactive' => Data::accountQuery($query, $condition),
            default => $query,
        };
    }

    /** @return array<string, float> */
    private static function capacity(Worker $worker): array
    {
        return Data::capacity($worker);
    }

    private static function applyFinancialStatusFilter(Builder $query, string $status): Builder
    {
        return Data::matching($query, fn (Worker $worker): bool => Data::fundingStatus($worker) === $status);
    }

    private static function applyFinancialBlockFilter(Builder $query, bool $blocked): Builder
    {
        return Data::matching($query, fn (Worker $worker): bool => (Data::fundingStatus($worker) !== 'active') === $blocked);
    }

    private static function applyReservedActiveCommissionFilter(Builder $query, bool $hasReservedCommission): Builder
    {
        return Data::matching($query, fn (Worker $worker): bool => (Data::capacity($worker)['activeReservedCommission'] > 0) === $hasReservedCommission);
    }

    private static function genderLabel(?string $gender): string
    {
        return match ($gender) {
            'male' => __('cleaning_admin.workers.gender_options.male'),
            'female' => __('cleaning_admin.workers.gender_options.female'),
            default => '-',
        };
    }

    private static function genderColor(?string $gender): string
    {
        return match ($gender) {
            'male' => 'info',
            'female' => 'warning',
            default => 'gray',
        };
    }

    private static function depositStatusLabel(?string $status): string
    {
        return $status === null ? '—' : __('cleaning_admin.worker_workspace.funding.'.$status);
    }

    private static function depositStatusColor(?string $status): string
    {
        return match ($status) {
            WorkerFinancialAccountStatusService::ACTIVE => 'success',
            WorkerFinancialAccountStatusService::SUSPENDED => 'warning',
            WorkerFinancialAccountStatusService::INACTIVE,
            WorkerFinancialAccountStatusService::INSUFFICIENT_BALANCE => 'danger',
            default => 'gray',
        };
    }
}
