<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryCompanyStaff\Pages;

use App\Filament\Company\Resources\DeliveryCompanyStaff\DeliveryCompanyStaffResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Delivery\Models\DeliveryCompanyStaff;
use Modules\Delivery\Services\DeliveryCompanyContextService;

final class CreateDeliveryCompanyStaff extends CreateRecord
{
    protected static string $resource = DeliveryCompanyStaffResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(DeliveryCompanyStaffResource::canCreate(), 403);
        $actor = auth()->user();
        $company = app(DeliveryCompanyContextService::class)->resolveFromUser($actor);
        abort_unless((int) $company->owner_user_id === (int) $actor->id, 403);
        $data = Validator::make($data, [
            'account_name' => ['required', 'string', 'max:255'],
            'account_phone' => ['required', 'string', 'max:50', 'unique:users,phone'],
            'account_email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'temporary_password' => ['required', 'string', 'min:8', 'max:255'],
            'role_key' => ['required', 'in:operations'],
            'is_active' => ['required', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($actor, $company, $data): Model {
            // New account and membership are created atomically. A company may
            // not claim a pre-existing user by submitting an arbitrary ID.
            $user = User::query()->create([
                'name' => $data['account_name'], 'phone' => $data['account_phone'],
                'email' => $data['account_email'] ?? null, 'password' => $data['temporary_password'],
                'is_active' => true,
            ]);
            $staff = DeliveryCompanyStaff::query()->create([
                'user_id' => $user->id, 'company_id' => $company->id,
                'role_key' => 'operations', 'is_active' => $data['is_active'],
            ]);
            if ($staff->is_active) {
                $user->assignRole('delivery_company_staff');
            }
            activity('delivery_company')->causedBy($actor)->performedOn($staff)
                ->withProperties(['company_id' => $company->id, 'role_key' => 'operations', 'is_active' => $staff->is_active])->log('staff_created');
            return $staff;
        }, 3);
    }

    protected function getRedirectUrl(): string
    {
        return DeliveryCompanyStaffResource::getUrl('index', panel: 'company');
    }
}
