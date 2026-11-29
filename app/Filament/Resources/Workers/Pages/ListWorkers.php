<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\CleaningWorkers\Tables\CleaningWorkersTable;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Workers\Widgets\WorkerStats;
use App\Filament\Resources\Workers\WorkerResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

final class ListWorkers extends ListRecords
{
    protected static string $resource = WorkerResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('cleaning_admin.workers.plural');
    }

    public function getSubheading(): ?string
    {
        return __('cleaning_admin.pages.workers.list');
    }

    public function getTabs(): array
    {
        $tabs = [
            'all' => Tab::make(__('cleaning_admin.booking_workspace.all')),
            'active' => Tab::make(__('cleaning_admin.worker_workspace.account.active'))
                ->modifyQueryUsing(fn (Builder $query): Builder => CleaningWorkersTable::quickCondition($query, 'active')),
            'inactive' => Tab::make(__('cleaning_admin.worker_workspace.account.inactive'))
                ->modifyQueryUsing(fn (Builder $query): Builder => CleaningWorkersTable::quickCondition($query, 'inactive')),
            'suspended' => Tab::make(__('cleaning_admin.workers.fields.suspended'))
                ->modifyQueryUsing(fn (Builder $query): Builder => CleaningWorkersTable::quickCondition($query, 'suspended')),
        ];
        if (CleaningWorkerResource::canViewAny()) {
            $tabs += [
                'financially_blocked' => Tab::make(__('cleaning_admin.booking_workspace.financially_blocked_workers'))
                    ->modifyQueryUsing(fn (Builder $query): Builder => CleaningWorkerResource::canViewAny()
                        ? CleaningWorkersTable::quickCondition($query, 'financially_blocked') : $query->whereRaw('1 = 0')),
                'debt' => Tab::make(__('cleaning_admin.booking_workspace.workers_with_debt'))
                    ->modifyQueryUsing(fn (Builder $query): Builder => CleaningWorkerResource::canViewAny()
                        ? CleaningWorkersTable::quickCondition($query, 'debt') : $query->whereRaw('1 = 0')),
            ];
        }

        return $tabs;
    }

    public function getTabsContentComponent(): Component
    {
        return parent::getTabsContentComponent()->extraAttributes(['class' => 'cleaning-booking-task-tabs']);
    }

    protected function getHeaderWidgets(): array
    {
        return [
            WorkerStats::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createWorker')
                ->label(__('cleaning_admin.workers.add'))
                ->icon('heroicon-o-user-plus')
                ->visible(fn (): bool => WorkerResource::canCreate())
                ->url(WorkerResource::getUrl('create')),
            Action::make('createSupervisor')
                ->label(__('cleaning_admin.supervisors.add'))
                ->icon('heroicon-o-user-plus')
                ->color('gray')
                ->visible(fn (): bool => UserResource::canCreateSupervisor())
                ->url(UserResource::getUrl('create', ['account' => 'supervisor'])),
            Action::make('manageSupervisors')
                ->label(__('cleaning_admin.supervisors.manage'))
                ->icon('heroicon-o-user-group')
                ->color('gray')
                ->visible(fn (): bool => SystemUserResource::canViewAny())
                ->url(SystemUserResource::getUrl('index', ['filters' => ['module_type' => ['value' => 'supervisor']]])),
        ];
    }
}
