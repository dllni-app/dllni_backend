<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Schemas;

use App\Models\Worker;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\Workers\Support\WorkerDashboardHistory as History;
use BackedEnum;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Modules\Cleaning\Services\DepositService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;

final class WorkerInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $profile = \App\Filament\Resources\CleaningWorkers\Schemas\CleaningWorkerInfolist::sections();

        return $schema->columns(1)->components([
            \Filament\Schemas\Components\Tabs::make(__('cleaning_admin.worker_workspace.profile'))
                ->livewireProperty('workerSection')
                ->tabs([
                    'profile' => \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.worker_workspace.profile'))
                        ->schema([
                            $profile['summary'],
                            $profile['statistics'],
                            Section::make(__('cleaning_admin.workers.sections.profile'))
                                ->schema([
                                    TextEntry::make('first_name')
                                        ->label(__('cleaning_admin.workers.fields.first_name'))
                                        ->placeholder('-'),
                                    TextEntry::make('gender')
                                        ->label(__('cleaning_admin.workers.fields.gender'))
                                        ->formatStateUsing(fn ($state): string => self::formatGender($state))
                                        ->placeholder('-'),
                                    TextEntry::make('birthday')
                                        ->label(__('cleaning_admin.workers.fields.birthday'))
                                        ->date('Y-m-d')
                                        ->placeholder('-'),
                                    TextEntry::make('bio')
                                        ->label(__('cleaning_admin.workers.fields.bio'))
                                        ->placeholder('-')
                                        ->columnSpanFull(),
                                ])
                                ->columns(2)
                                ->columnSpanFull(),

                        ]),
                    'history' => \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.worker_workspace.history'))
                        ->schema([
                            Section::make(__('cleaning_admin.worker_workspace.history'))
                                ->description(__('cleaning_admin.worker_workspace.history_note'))
                                ->schema([self::historyEntry()])->columnSpanFull(),
                        ])->visible(fn (): bool => CleaningBookingResource::canViewAny()),
                    'reviews' => \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.worker_workspace.reviews'))
                        ->schema([$profile['reviews']]),
                    'finance' => \Filament\Schemas\Components\Tabs\Tab::make(__('cleaning_admin.worker_workspace.finance'))
                        ->schema([
                            Grid::make(12)->schema([
                        Section::make('ملخص المبالغ')
                            ->schema([
                                TextEntry::make('gross_revenue')
                                    ->label(__('cleaning_admin.workers.fields.gross_revenue'))
                                    ->state(fn (Worker $record): string => self::money(self::financialSummary($record)['gross_revenue']))
                                    ->weight('bold'),
                                TextEntry::make('worker_net_earnings')
                                    ->label(__('cleaning_admin.workers.fields.worker_net_earnings'))
                                    ->state(fn (Worker $record): string => self::money(self::financialSummary($record)['worker_net_earnings']))
                                    ->weight('bold'),
                                TextEntry::make('admin_margin_total')
                                    ->label(__('cleaning_admin.workers.fields.admin_margin_total'))
                                    ->state(fn (Worker $record): string => self::money(self::financialSummary($record)['admin_margin_total']))
                                    ->weight('bold'),
                                TextEntry::make('completed_jobs_count')
                                    ->label(__('cleaning_admin.workers.fields.completed_jobs_count'))
                                    ->state(fn (Worker $record): string => self::formatInteger(self::financialSummary($record)['completed_jobs_count']))
                                    ->weight('bold'),
                            ])
                            ->columns(2)
                            ->columnSpan(6),
                        Section::make('ملخص التأمين')
                            ->schema([
                                TextEntry::make('security_deposit_status')
                                    ->label(__('cleaning_admin.workers.fields.security_deposit_status'))
                                    ->badge()
                                    ->color(fn (mixed $state): string => self::depositStatusColor($state))
                                    ->state(fn (Worker $record): string => self::depositStatusLabel($record)),
                                TextEntry::make('current_balance')
                                    ->label(__('cleaning_admin.workers.fields.current_balance'))
                                    ->state(fn (Worker $record): string => self::money(self::depositSummary($record)['current_balance']))
                                    ->weight('bold'),
                                TextEntry::make('deposited_total')
                                    ->label(__('cleaning_admin.workers.fields.deposited_total'))
                                    ->state(fn (Worker $record): string => self::money(self::depositSummary($record)['deposited_total']))
                                    ->weight('bold'),
                                TextEntry::make('withdrawn_total')
                                    ->label(__('cleaning_admin.workers.fields.withdrawn_total'))
                                    ->state(fn (Worker $record): string => self::money(self::depositSummary($record)['withdrawn_total']))
                                    ->weight('bold'),
                                TextEntry::make('minimum_required')
                                    ->label(__('cleaning_admin.workers.fields.minimum_required'))
                                    ->state(fn (Worker $record): string => self::money(self::depositSummary($record)['minimum_required']))
                                    ->weight('bold'),
                                TextEntry::make('max_negative_balance')
                                    ->label(__('cleaning_admin.workers.fields.max_negative_balance'))
                                    ->state(fn (Worker $record): string => self::money(self::depositSummary($record)['max_negative_balance']))
                                    ->weight('bold'),
                                TextEntry::make('exceedance_amount')
                                    ->label(__('cleaning_admin.workers.fields.exceedance_amount'))
                                    ->state(fn (Worker $record): string => self::formatExceedance(self::depositSummary($record)['exceedance_amount']))
                                    ->badge()
                                    ->color(fn (Worker $record): string => self::depositSummary($record)['exceedance_amount'] !== null ? 'danger' : 'success'),
                                TextEntry::make('dispatch_eligibility')
                                    ->label(__('cleaning_admin.workers.fields.dispatch_eligibility'))
                                    ->state(fn (Worker $record): string => self::depositSummary($record)['is_eligible_for_dispatch']
                                        ? __('cleaning_admin.workers.eligibility.eligible')
                                        : __('cleaning_admin.workers.eligibility.ineligible'))
                                    ->badge()
                                    ->color(fn (Worker $record): string => self::depositSummary($record)['is_eligible_for_dispatch'] ? 'success' : 'danger'),
                            ])
                            ->columns(2)
                            ->columnSpan(6),
                            ])->columnSpanFull(),
                        ]),
                ])
                ->extraAttributes(['class' => 'cleaning-booking-task-tabs'])
                ->columnSpanFull(),
        ]);
    }

    private static function formatGender(mixed $state): string
    {
        $value = is_string($state) ? $state : null;

        if ($value === null || $value === '') {
            return '-';
        }

        return __('cleaning_admin.workers.gender_options.'.$value) ?: $value;
    }

    private static function depositSummary(Worker $worker): array
    {
        static $cache = [];

        if (isset($cache[$worker->id])) {
            return $cache[$worker->id];
        }

        $worker->loadMissing('deposit');
        $payload = app(DepositService::class)->depositStatusPayload($worker);

        return $cache[$worker->id] = [
            'current_balance' => $payload['currentBalance'],
            'deposited_total' => $payload['depositedTotal'],
            'withdrawn_total' => $payload['withdrawnTotal'],
            'minimum_required' => $payload['minimumRequired'],
            'max_negative_balance' => $payload['maxNegativeBalance'],
            'exceedance_amount' => $payload['exceedanceAmount'],
            'is_eligible_for_dispatch' => $payload['isEligibleForNewRequests'],
        ];
    }

    private static function historyEntry(): RepeatableEntry
    {
        $prefix = 'cleaning_admin.worker_workspace.';
        $columns = [
            TableColumn::make(__('cleaning_admin.workers.fields.booking_id')),
            TableColumn::make(__($prefix.'booking_type')),
            TableColumn::make(__($prefix.'scheduled')),
        ];
        $entries = [
            TextEntry::make('booking_number')
                ->formatStateUsing(fn (string $state): string => \Modules\Cleaning\Models\CleaningBooking::displayNumber($state))
                ->url(fn (TextEntry $component): string => CleaningBookingResource::getUrl('view', ['record' => data_get($component->getContainer()->getConstantState(), 'booking_id')]))
                ->color('primary')->weight('medium')
                ->extraAttributes(['dir' => 'ltr']),
            TextEntry::make('booking_type')
                ->formatStateUsing(fn (string $state): string => __($prefix.'booking_types.'.$state)),
            TextEntry::make('scheduled')->extraAttributes(['dir' => 'ltr']),
        ];

            $columns[] = TableColumn::make(__($prefix.'history_status'));
            $columns[] = TableColumn::make(__('cleaning_admin.supervisors.singular'));
            $columns[] = TableColumn::make(__($prefix.'order_rating'));
            $columns[] = TableColumn::make(__($prefix.'rating_comment'));
            $entries[] = TextEntry::make('worker_status')
                ->formatStateUsing(fn (string $state): string => self::historyStatus($state))
                ->badge()
                ->color(fn (string $state): string => match ($state) {
                    'completed' => 'success',
                    'cancelled', 'rejected', 'withdrawn' => 'danger',
                    'in_progress' => 'info',
                    default => 'gray',
                })
                ->helperText(function (TextEntry $component) use ($prefix): ?string {
                    $row = $component->getContainer()->getConstantState();

                    return data_get($row, 'execution_status') !== data_get($row, 'worker_status')
                        ? __($prefix.'booking_status_short', ['status' => self::historyStatus(data_get($row, 'execution_status'))]) : null;
                });
            $entries[] = TextEntry::make('supervisor')->placeholder('—')->wrap();
            $entries[] = TextEntry::make('review_rating')
                ->formatStateUsing(fn ($state): string => $state.' / 5')
                ->extraAttributes(['dir' => 'ltr'])
                ->icon('heroicon-m-star')->iconColor('warning')->placeholder('—')
                ->helperText(fn (TextEntry $component): ?string => filled($scope = data_get($component->getContainer()->getConstantState(), 'review_scope'))
                    ? __($prefix.'rating_scopes.'.$scope) : null);
            $entries[] = TextEntry::make('review_comment')->placeholder('—')->wrap()
                ->lineClamp(2)->tooltip(fn (?string $state): ?string => $state);

        return RepeatableEntry::make('worker_history_rows')
            ->hiddenLabel()
            ->state(fn (Worker $record): array => History::rows($record))
            ->placeholder(__($prefix.'no_history'))
            ->table($columns)
            ->schema(array_map(fn (TextEntry $entry): TextEntry => $entry->hiddenLabel()->size('sm'), $entries))
            ->columnSpanFull();
    }

    private static function historyStatus(?string $state): string
    {
        if ($state === null) {
            return '—';
        }
        $key = 'cleaning_admin.worker_workspace.states.'.$state;
        return trans()->has($key) ? __($key) : str_replace('_', ' ', $state);
    }

    private static function formatExceedance(?float $amount): string
    {
        if ($amount === null) {
            return '-';
        }

        return self::money($amount);
    }

    private static function depositStatusLabel(Worker $worker): string
    {
        $status = is_string($worker->security_deposit_status) && $worker->security_deposit_status !== ''
            ? $worker->security_deposit_status
            : 'active';

        return match ($status) {
            'active' => 'نشط',
            'insufficient_balance' => 'رصيد غير كافٍ',
            'missing_deposit' => 'لا يوجد تأمين',
            'suspended' => 'معلق',
            default => $status,
        };
    }

    private static function depositStatusColor(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? $state->value : (string) $state;

        return match ($value) {
            'active', 'نشط' => 'success',
            'insufficient_balance', 'رصيد غير كافٍ' => 'warning',
            'missing_deposit', 'لا يوجد تأمين', 'suspended', 'معلق' => 'danger',
            default => 'gray',
        };
    }

    private static function accountStatusLabel(Worker $worker): string
    {
        if ($worker->is_suspended) {
            return 'معلق';
        }

        return $worker->is_active ? 'نشط' : 'غير نشط';
    }

    private static function accountStatusColor(mixed $state): string
    {
        return match ((string) $state) {
            'نشط' => 'success',
            'معلق' => 'danger',
            default => 'gray',
        };
    }

    private static function booleanColor(mixed $state): string
    {
        return (string) $state === __('cleaning_admin.boolean.yes') ? 'success' : 'gray';
    }

    private static function fallbackAvatarUrl(Worker $worker): string
    {
        $name = rawurlencode($worker->user?->name ?: $worker->first_name ?: 'Worker');

        return "https://ui-avatars.com/api/?name={$name}&background=0f766e&color=ffffff";
    }

    private static function workerAvatarUrl(Worker $worker): ?string
    {
        $media = $worker->getFirstMedia('avatar');

        if ($media === null) {
            return null;
        }

        return '/storage/'.mb_ltrim($media->getPathRelativeToRoot(), '/');
    }

    private static function formatTrustScore(Worker $worker): string
    {
        return self::formatInteger($worker->trust_score);
    }

    private static function formatInteger(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return number_format((float) $value, 0, '.', ',');
    }

    private static function formatDecimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return number_format((float) $value, 1, '.', ',');
    }

    private static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', ',').' '.config('app.currency', 'SYP');
    }

    private static function financialSummary(Worker $worker): array
    {
        static $cache = [];

        if (isset($cache[$worker->id])) {
            return $cache[$worker->id];
        }

        $bookings = CleaningBooking::query()
            ->where(function (Builder $query) use ($worker): void {
                $query->where('worker_id', $worker->id)
                    ->orWhereHas('workerAssignments', function (Builder $assignments) use ($worker): void {
                        $assignments
                            ->where('worker_id', $worker->id)
                            ->where('status', CleaningBookingWorkerAssignmentStatus::Accepted->value);
                    });
            })
            ->where('status', CleaningBookingStatus::Completed->value)
            ->with(['workerAssignments' => function (HasMany $assignments) use ($worker): void {
                $assignments->where('worker_id', $worker->id);
            }])
            ->get();

        $grossRevenue = (float) $bookings->sum(fn (CleaningBooking $booking): float => self::bookingGrossAmount($booking));
        $adminMarginTotal = (float) $bookings->sum(fn (CleaningBooking $booking): float => self::bookingAdminAmount($booking, $worker->id));
        $workerNetEarnings = max(0.0, round($grossRevenue - $adminMarginTotal, 2));

        return $cache[$worker->id] = [
            'completed_jobs_count' => $bookings->count(),
            'gross_revenue' => round($grossRevenue, 2),
            'worker_net_earnings' => round($workerNetEarnings, 2),
            'admin_margin_total' => round($adminMarginTotal, 2),
        ];
    }

    private static function bookingAdminAmount(CleaningBooking $booking, int $workerId): float
    {
        $assignment = $booking->relationLoaded('workerAssignments')
            ? $booking->workerAssignments->firstWhere('worker_id', $workerId)
            : null;

        if ($assignment instanceof \Modules\Cleaning\Models\CleaningBookingWorkerAssignment) {
            return (float) $assignment->admin_margin_amount;
        }

        return (float) ($booking->admin_margin_amount ?? 0);
    }

    private static function bookingGrossAmount(CleaningBooking $booking): float
    {
        return (float) ($booking->total_price ?? 0);
    }
}
