<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryCompanyStaff\Pages;

use App\Filament\Company\Resources\DeliveryCompanyStaff\DeliveryCompanyStaffResource;
use Filament\Resources\Pages\EditRecord;
use Modules\Delivery\Models\DeliveryCompanyStaff;
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class EditDeliveryCompanyStaff extends EditRecord
{
    protected static string $resource = DeliveryCompanyStaffResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $staff = DeliveryCompanyStaffResource::getEloquentQuery()->findOrFail($this->record->getKey());
        abort_unless(DeliveryCompanyStaffResource::canEdit($staff), 403);

        return Validator::make($data, [
            'role_key' => ['required', 'in:operations'],
            'is_active' => ['required', 'boolean'],
        ])->validate();
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $staff = DeliveryCompanyStaffResource::getEloquentQuery()->lockForUpdate()->findOrFail($record->getKey());
            abort_unless(DeliveryCompanyStaffResource::canEdit($staff), 403);
            $before = $staff->is_active;
            $staff->fill(['role_key' => 'operations', 'is_active' => $data['is_active']])->save();
            if ($staff->is_active) {
                $staff->user?->assignRole('delivery_company_staff');
            } else {
                $staff->user?->removeRole('delivery_company_staff');
                $staff->user?->tokens()->delete();
            }
            activity('delivery_company')->causedBy(auth()->user())->performedOn($staff)
                ->withProperties(['company_id' => $staff->company_id, 'before_active' => $before, 'after_active' => $staff->is_active])->log('staff_membership_updated');
            return $staff;
        }, 3);
    }

    protected function getRedirectUrl(): string
    {
        return DeliveryCompanyStaffResource::getUrl('index', panel: 'company');
    }
}
