<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryDrivers\Pages;

use App\Enums\UserModuleType;
use App\Filament\Company\Resources\DeliveryDrivers\DeliveryDriverResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Delivery\Enums\DeliveryDriverAvailabilityStatus;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Services\DeliveryCompanyContextService;
use Modules\Delivery\Services\FinancialLedgerService;

final class CreateDeliveryDriver extends CreateRecord
{
    protected static string $resource = DeliveryDriverResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(DeliveryDriverResource::canCreate(), 403);
        $actor = auth()->user();
        $company = app(DeliveryCompanyContextService::class)->resolveFromUser($actor);
        $data = Validator::make($data, [
            'account_name' => ['required', 'string', 'max:255'],
            'account_phone' => ['required', 'string', 'max:20', 'unique:users,phone'],
            'account_email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'temporary_password' => ['required', 'string', 'min:8', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'vehicle_type' => ['nullable', 'string', 'max:100'],
            'plate_number' => ['nullable', 'string', 'max:50'],
        ])->validate();

        return DB::transaction(function () use ($data, $actor, $company): Model {
            $user = User::query()->create([
                'name' => $data['account_name'], 'phone' => $data['account_phone'],
                'email' => $data['account_email'] ?? null, 'password' => $data['temporary_password'],
                'module_type' => UserModuleType::DeliveryDriver->value, 'is_active' => true,
            ]);
            $driver = DeliveryDriver::query()->create([
                'company_id' => $company->id, 'user_id' => $user->id,
                'first_name' => $data['first_name'], 'phone' => $data['phone'] ?? $data['account_phone'],
                'vehicle_type' => $data['vehicle_type'] ?? null, 'plate_number' => $data['plate_number'] ?? null,
                'availability_status' => DeliveryDriverAvailabilityStatus::Offline->value,
                'is_active' => true, 'is_suspended' => false,
                'trust_score' => (int) config('delivery.trust.default_score', 100),
            ]);
            app(FinancialLedgerService::class)->ensureAccount($driver);
            activity('delivery_company')->causedBy($actor)->performedOn($driver)
                ->withProperties(['company_id' => $company->id])->log('driver_created');
            return $driver;
        }, 3);
    }

    protected function getRedirectUrl(): string
    {
        return DeliveryDriverResource::getUrl('view', ['record' => $this->record], panel: 'company');
    }
}
