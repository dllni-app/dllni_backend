<?php

declare(strict_types=1);

namespace App\Filament\Company\Resources\DeliveryCompanyStaff\Schemas;

use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class DeliveryCompanyStaffForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('delivery_company.staff.sections.account'))->schema([
                TextInput::make('account_name')->label(__('delivery_company.staff.fields.name'))->required()->maxLength(255)->visibleOn('create')->dehydrated(fn (string $operation): bool => $operation === 'create'),
                TextInput::make('account_phone')->label(__('delivery_company.staff.fields.phone'))->required()->tel()->maxLength(50)->unique(User::class, 'phone')->visibleOn('create')->dehydrated(fn (string $operation): bool => $operation === 'create'),
                TextInput::make('account_email')->label(__('delivery_company.staff.fields.email'))->required()->email()->maxLength(255)->unique(User::class, 'email')->visibleOn('create')->dehydrated(fn (string $operation): bool => $operation === 'create'),
                TextInput::make('temporary_password')->label(__('delivery_company.drivers.fields.initial_password'))->password()->required()->minLength(8)->maxLength(255)->visibleOn('create')->dehydrated(fn (string $operation): bool => $operation === 'create'),
                Select::make('role_key')->label(__('delivery_company.staff.fields.role'))->required()->default('operations')->options(['operations' => __('delivery_company.staff.roles.operations')]),
                Toggle::make('is_active')->label(__('delivery_company.staff.fields.is_active'))->default(true),
            ])->columns(2),
        ]);
    }
}
