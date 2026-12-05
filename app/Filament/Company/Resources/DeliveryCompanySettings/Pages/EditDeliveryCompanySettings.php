<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryCompanySettings\Pages;

use App\Filament\Company\Resources\DeliveryCompanySettings\DeliveryCompanySettingsResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class EditDeliveryCompanySettings extends EditRecord
{
    protected static string $resource = DeliveryCompanySettingsResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $data = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'], 'legal_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'], 'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ])->validate();
        return DB::transaction(function () use ($record, $data): Model {
            $company = DeliveryCompanySettingsResource::getEloquentQuery()->lockForUpdate()->findOrFail($record->getKey());
            abort_unless(DeliveryCompanySettingsResource::canEdit($company) && (int) $company->owner_user_id === (int) auth()->id(), 403);
            $company->fill($data)->save();
            activity('delivery_company')->causedBy(auth()->user())->performedOn($company)
                ->withProperties(['company_id' => $company->id, 'changed_fields' => array_keys($company->getChanges())])->log('company_profile_updated');
            return $company;
        }, 3);
    }

    protected function getRedirectUrl(): string
    {
        return DeliveryCompanySettingsResource::getUrl('edit', ['record' => $this->record], panel: 'company');
    }
}
