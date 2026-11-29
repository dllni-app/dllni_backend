<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use App\Filament\Resources\Workers\WorkerResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Modules\Cleaning\Services\SupervisedTeamService;
use Spatie\Permission\Models\Role;

final class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    #[Locked]
    public bool $supervisorMode = false;

    protected ?bool $hasDatabaseTransactions = true;

    public function mount(): void
    {
        $this->supervisorMode = request()->query('account') === 'supervisor';
        parent::mount();
    }

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();
        if ($this->supervisorMode) {
            abort_unless(UserResource::canCreateSupervisor(), 403);
        }
    }

    public function form(Schema $schema): Schema
    {
        return UserForm::configure($schema, supervisor: $this->supervisorMode);
    }

    public function getTitle(): string
    {
        return $this->supervisorMode ? __('cleaning_admin.supervisors.add') : 'إضافة مدير نظام';
    }

    public function getSubheading(): ?string
    {
        return $this->supervisorMode ? __('cleaning_admin.supervisors.description') : null;
    }

    public function getBreadcrumbs(): array
    {
        return $this->supervisorMode ? [
            WorkerResource::getUrl('index') => __('cleaning_admin.workers.nav_label'),
            __('cleaning_admin.supervisors.add'),
        ] : parent::getBreadcrumbs();
    }

    protected function getCreateFormAction(): Action
    {
        $action = parent::getCreateFormAction();

        return $this->supervisorMode ? $action->label(__('cleaning_admin.supervisors.add')) : $action;
    }

    protected function getCancelFormAction(): Action
    {
        return $this->supervisorMode
            ? Action::make('cancel')->label(__('filament-panels::resources/pages/create-record.form.actions.cancel.label'))
                ->color('gray')->url(WorkerResource::getUrl('index'))
            : parent::getCancelFormAction();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if ($this->supervisorMode) {
            unset($data['role_id']);
            $data['module_type'] = null;
            $data['is_active'] = true;
        }

        return $data;
    }

    public function afterCreate(): void
    {
        if ($this->supervisorMode) {
            $this->record->assignRole(Role::findByName(SupervisedTeamService::ROLE, 'web'));

            return;
        }
        $roleId = $this->form->getState()['role_id'] ?? null;
        $role = $roleId ? Role::find($roleId) : null;

        if ($role) {
            abort_if($role->name === SupervisedTeamService::ROLE, 403);
            $this->record->assignRole($role->name);
        }
    }

    public function canCreateAnother(): bool
    {
        return ! $this->supervisorMode && parent::canCreateAnother();
    }

    protected function getRedirectUrl(): string
    {
        if ($this->supervisorMode) {
            return SystemUserResource::canView($this->record)
                ? SystemUserResource::getUrl('view', ['record' => $this->record])
                : WorkerResource::getUrl('index');
        }

        return parent::getRedirectUrl();
    }
}
