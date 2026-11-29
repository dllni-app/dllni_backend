<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Support\ArabicDashboardLabels;
use App\Models\User;
use App\Support\SyrianPhoneNumber;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Modules\Cleaning\Services\SupervisedTeamService;
use Spatie\Permission\Models\Role;

final class UserForm
{
    public static function configure(Schema $schema, bool $supervisor = false): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('الاسم')
                    ->required()->maxLength(255),
                TextInput::make('email')
                    ->label('البريد الإلكتروني')
                    ->email()
                    ->required(! $supervisor)
                    ->unique(ignoreRecord: true),
                TextInput::make('phone')
                    ->label('رقم الهاتف')
                    ->when($supervisor, fn (TextInput $field): TextInput => $field
                        ->tel()->required()->placeholder('+9639XXXXXXXX')
                        ->regex('/^\+9639[0-9]{8}$/')
                        ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                            if (is_string($value) && User::query()->whereIn('phone', SyrianPhoneNumber::aliases($value))->exists()) {
                                $fail(__('cleaning_admin.supervisors.phone_taken'));
                            }
                        })),
                Select::make('role_id')
                    ->label('الدور')
                    ->placeholder('اختر الدور')
                    ->options(fn (): array => Role::query()
                        ->where('guard_name', 'web')
                        ->where('name', '!=', SupervisedTeamService::ROLE)
                        ->orderBy('name')
                        ->get(['id', 'name'])
                        ->mapWithKeys(fn (Role $role): array => [
                            $role->id => ArabicDashboardLabels::roleName($role->name),
                        ])
                        ->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->hidden($supervisor)
                    ->dehydrated(true),
                TextInput::make('password')
                    ->label('كلمة المرور')
                    ->password()
                    ->when($supervisor, fn (TextInput $field): TextInput => $field->minLength(8)->maxLength(255)->revealable())
                    ->dehydrateStateUsing(fn (?string $state): ?string => blank($state) ? null : $state)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->required(fn (string $operation): bool => $operation === 'create'),
                ...($supervisor ? [
                    TextInput::make('password_confirmation')
                        ->label(__('cleaning_admin.supervisors.confirm_password'))
                        ->password()->required()->same('password')->dehydrated(false),
                ] : []),
            ]);
    }
}
