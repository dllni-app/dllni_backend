<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Tables;

use App\Filament\Support\AdminBooleanStatus;
use App\Filament\Resources\SystemUsers\Support\ResetAccountPasswordAction;
use App\Filament\Resources\Workers\Support\WorkerSuspensionActions;
use App\Filament\Resources\Workers\Support\WorkerGpsIndicator;
use App\Models\Worker;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Cleaning\Services\WorkerCompliancePilotEnrollmentService;

final class WorkersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => WorkerGpsIndicator::withHealth($query))
            ->poll(WorkerGpsIndicator::canView() ? '60s' : null)
            ->columns([
                TextColumn::make('id')
                    ->label(self::headerLabel(
                        __('cleaning_admin.workers.fields.id'),
                        __('cleaning_admin.column_descriptions.id'),
                    ))
                    ->sortable(),
                TextColumn::make('first_name')
                    ->label(__('cleaning_admin.workers.fields.first_name'))
                    ->formatStateUsing(fn (string $state, Worker $record) => WorkerGpsIndicator::name($record, $state))
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label(__('cleaning_admin.workers.fields.user_name'))
                    ->searchable(),
                TextColumn::make('birthday')
                    ->label(__('cleaning_admin.workers.fields.birthday'))
                    ->date('Y-m-d')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('gender')
                    ->label(__('cleaning_admin.workers.fields.gender'))
                    ->formatStateUsing(fn ($state): string => match ($state) {
                        'male' => __('cleaning_admin.workers.gender_options.male'),
                        'female' => __('cleaning_admin.workers.gender_options.female'),
                        default => (string) ($state ?? '-'),
                    })
                    ->searchable(),
                TextColumn::make('user.phone')
                    ->label(self::headerLabel(
                        __('cleaning_admin.workers.fields.phone'),
                        __('cleaning_admin.column_descriptions.phone'),
                    )),
                TextColumn::make('bio')
                    ->label(__('cleaning_admin.workers.fields.bio'))
                    ->limit(35)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('trust_score')
                    ->label(self::headerLabel(
                        __('cleaning_admin.workers.fields.trust_score'),
                        __('cleaning_admin.column_descriptions.trust_score'),
                    ))
                    ->sortable(),
                TextColumn::make('average_rating')
                    ->label(self::headerLabel(
                        __('cleaning_admin.workers.fields.average_rating'),
                        __('cleaning_admin.column_descriptions.average_rating'),
                    ))
                    ->sortable(),
                TextColumn::make('total_completed_jobs')
                    ->label(self::headerLabel(
                        __('cleaning_admin.workers.fields.total_completed_jobs'),
                        __('cleaning_admin.column_descriptions.total_completed_jobs'),
                    ))
                    ->sortable(),
                AdminBooleanStatus::column('is_suspended')
                    ->label(__('cleaning_admin.workers.fields.suspended'))
                    ->tooltip(__('cleaning_admin.column_descriptions.is_suspended')),
            ])
            ->filters([
                TernaryFilter::make('is_suspended')->label(__('cleaning_admin.workers.fields.suspended')),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label(__('cleaning_admin.workers.view'))
                    ->modal(),
                ...WorkerSuspensionActions::make(),
                ...self::complianceActions(),
                ResetAccountPasswordAction::make(),
                EditAction::make()
                    ->label(__('cleaning_admin.workers.edit'))
                    ->modal(),
            ]);
    }

    public static function complianceActions(): array
    {
        return [
                Action::make('enableCompliancePilot')
                    ->label(__('worker_compliance.settings.enroll_worker'))
                    ->icon('heroicon-o-map-pin')
                    ->color('warning')
                    ->visible(static fn (Worker $record): bool => (auth()->user()?->can('cleaning.worker_compliance.configure') ?? false)
                        && ! app(WorkerCompliancePilotEnrollmentService::class)->isEnrolled($record))
                    ->requiresConfirmation()
                    ->modalDescription(__('worker_compliance.settings.enroll_confirm'))
                    ->action(static fn (Worker $record) => app(WorkerCompliancePilotEnrollmentService::class)
                        ->setEnrollment($record, auth()->user(), true)),
                Action::make('disableCompliancePilot')
                    ->label(__('worker_compliance.settings.unenroll_worker'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(static fn (Worker $record): bool => (auth()->user()?->can('cleaning.worker_compliance.configure') ?? false)
                        && app(WorkerCompliancePilotEnrollmentService::class)->isEnrolled($record))
                    ->requiresConfirmation()
                    ->modalDescription(__('worker_compliance.settings.unenroll_confirm'))
                    ->action(static fn (Worker $record) => app(WorkerCompliancePilotEnrollmentService::class)
                        ->setEnrollment($record, auth()->user(), false)),
        ];
    }

    private static function headerLabel(string $label, string $description): HtmlString
    {
        return new HtmlString(
            '<span style="display:flex;flex-direction:column;line-height:1.2;">'
                .'<span style="display:block;font-weight:600;color:inherit;">'.e($label).'</span>'
                .'<span style="display:block;margin-top:2px;font-size:11px;font-weight:400;color:#9ca3af;">'.e($description).'</span>'
                .'</span>',
        );
    }
}
