<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Models\User;
use Database\Seeders\RequestedTestUsersSeeder;
use Illuminate\Support\Facades\Hash;
use Modules\Delivery\Database\Seeders\DeliveryCompanyLoginSeeder as LoginSeeder;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryCompanyStaff;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryFinancialAccount;

it('provisions a distinct company administrator and courier through the normal demo seeder', function (): void {
    $this->seed(RequestedTestUsersSeeder::class);
    $owner = User::where('email', LoginSeeder::OWNER_EMAIL)->sole();
    $courier = User::where('email', LoginSeeder::DRIVER_EMAIL)->sole();
    $company = DeliveryCompany::where('owner_user_id', $owner->id)->sole();
    $driver = DeliveryDriver::where('user_id', $courier->id)->sole();

    expect($owner->id)->not->toBe($courier->id)
        ->and(Hash::check(LoginSeeder::OWNER_PASSWORD, $owner->password))->toBeTrue()
        ->and(Hash::check(LoginSeeder::DRIVER_PASSWORD, $courier->password))->toBeTrue()
        ->and($owner->canAccessPanel(filament()->getPanel('company')))->toBeTrue()
        ->and($courier->canAccessPanel(filament()->getPanel('company')))->toBeFalse()
        ->and($courier->module_type)->toBe(UserModuleType::DeliveryDriver)
        ->and((int) $driver->company_id)->toBe($company->id)
        ->and($company->address)->not->toBeNull()
        ->and($driver->plate_number)->not->toBeNull();

    expect(DeliveryCompanyStaff::where('company_id', $company->id)->where('user_id', $owner->id)->where('is_active', true)->exists())->toBeTrue()
        ->and(DeliveryFinancialAccount::where('owner_type', DeliveryCompany::class)->where('owner_id', $company->id)->count())->toBe(1)
        ->and(DeliveryFinancialAccount::where('owner_type', DeliveryDriver::class)->where('owner_id', $driver->id)->count())->toBe(1);

    $driver->update(['availability_status' => 'busy']);
    $company->update(['financial_limit' => 200000]);
    $this->seed(LoginSeeder::class);

    expect(DeliveryCompany::count())->toBe(1)
        ->and(DeliveryDriver::count())->toBe(1)
        ->and(DeliveryCompanyStaff::count())->toBe(1)
        ->and(DeliveryFinancialAccount::count())->toBe(2)
        ->and($driver->fresh()->availability_status)->toBe('busy')
        ->and((float) $company->fresh()->financial_limit)->toBe(200000.0);
});

it('upgrades the legacy courier-owned fixture without replacing the company or driver', function (): void {
    $courier = User::factory()->create([
        'email' => LoginSeeder::DRIVER_EMAIL, 'phone' => LoginSeeder::DRIVER_PHONE,
        'module_type' => UserModuleType::DeliveryDriver,
    ]);
    $company = DeliveryCompany::factory()->create([
        'owner_user_id' => $courier->id, 'name' => 'دليلني للتوصيل', 'phone' => LoginSeeder::DRIVER_PHONE,
    ]);
    $driver = DeliveryDriver::factory()->create(['company_id' => $company->id, 'user_id' => $courier->id]);

    $this->seed(LoginSeeder::class);

    $owner = User::where('email', LoginSeeder::OWNER_EMAIL)->sole();
    expect($company->fresh()->owner_user_id)->toBe($owner->id)
        ->and((int) $driver->fresh()->company_id)->toBe($company->id)
        ->and(DeliveryCompany::count())->toBe(1)
        ->and(DeliveryDriver::count())->toBe(1);
});

it('refuses to seize a courier already linked to an unrelated company', function (): void {
    $courier = User::factory()->create([
        'email' => LoginSeeder::DRIVER_EMAIL, 'phone' => LoginSeeder::DRIVER_PHONE,
        'module_type' => UserModuleType::DeliveryDriver,
    ]);
    $company = DeliveryCompany::factory()->create();
    $driver = DeliveryDriver::factory()->create(['company_id' => $company->id, 'user_id' => $courier->id]);

    expect(fn () => $this->seed(LoginSeeder::class))->toThrow(RuntimeException::class);
    expect(User::where('email', LoginSeeder::OWNER_EMAIL)->exists())->toBeFalse()
        ->and((int) $driver->fresh()->company_id)->toBe($company->id);
});

it('refuses delivery login fixtures in production even when called directly', function (): void {
    config(['app.env' => 'production']);

    expect(fn () => $this->seed(LoginSeeder::class))->toThrow(RuntimeException::class);
    expect(User::whereIn('email', [LoginSeeder::OWNER_EMAIL, LoginSeeder::DRIVER_EMAIL])->exists())->toBeFalse()
        ->and(DeliveryCompany::count())->toBe(0);
});
