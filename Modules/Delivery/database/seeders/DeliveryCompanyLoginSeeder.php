<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Seeders;

use App\Enums\UserModuleType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Delivery\Enums\DeliveryDriverAvailabilityStatus;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryCompanyStaff;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Services\FinancialLedgerService;
use RuntimeException;
use Spatie\Permission\Models\Role;

/** Login fixtures only: never generate synthetic payment evidence in a shared database. */
final class DeliveryCompanyLoginSeeder extends Seeder
{
    public const OWNER_EMAIL = 'delivery.owner@dllni.sy';

    public const OWNER_PHONE = '+963944700001';

    public const OWNER_PASSWORD = 'password';

    public const DRIVER_EMAIL = 'mandoub.test@dllni.sy';

    public const DRIVER_PHONE = '+963900000001';

    public const DRIVER_PASSWORD = 'secret123';

    public function run(): void
    {
        if (! $this->isAllowed()) {
            throw new RuntimeException('Delivery login fixtures are restricted to development environments.');
        }

        DB::transaction(function (): void {
            if (DeliverySeedTarget::isDemo() && DeliveryCompany::query()->exists()
                && ! User::query()->where('email', self::OWNER_EMAIL)->exists()) {
                throw new RuntimeException('Use DeliveryBusinessDemoLoginUpgradeSeeder for an existing isolated business demo.');
            }

            if (! Role::query()->where('name', 'delivery_company_admin')->where('guard_name', 'web')->exists()) {
                $this->call(DeliveryPermissionsSeeder::class);
            }

            $owner = $this->account(self::OWNER_EMAIL, self::OWNER_PHONE, 'مؤيد العلي', self::OWNER_PASSWORD, null);
            $courier = $this->account(self::DRIVER_EMAIL, self::DRIVER_PHONE, 'فادي خليل', self::DRIVER_PASSWORD, UserModuleType::DeliveryDriver);
            $driver = DeliveryDriver::query()->where('user_id', $courier->id)->lockForUpdate()->first();
            $company = DeliveryCompany::query()->where('owner_user_id', $owner->id)->lockForUpdate()->first();
            $legacy = DeliveryCompany::query()->where('owner_user_id', $courier->id)->lockForUpdate()->first();

            // Upgrade only the exact legacy seed company, keeping its ID, orders and ledger.
            if ($legacy !== null) {
                if ($company !== null || $driver?->company_id !== $legacy->id
                    || $legacy->name !== 'دليلني للتوصيل'
                    || $legacy->phone !== self::DRIVER_PHONE
                    || $courier->roles()->exists()) {
                    throw new RuntimeException('Delivery login fixture conflicts with an existing company owner.');
                }
                $legacy->forceFill(['owner_user_id' => $owner->id])->save();
                $company = $legacy;
            }

            if ($driver !== null && ($company === null || (int) $driver->company_id !== (int) $company->id)) {
                throw new RuntimeException('Refusing to move an existing courier between companies.');
            }

            $company ??= DeliveryCompany::query()->create([
                'owner_user_id' => $owner->id,
                'name' => 'دليلني للتوصيل السريع',
                'legal_name' => 'شركة دليلني لخدمات التوصيل',
                'phone' => '+963211123456',
                'email' => 'ops@dllni-delivery.sy',
                'address' => 'حلب، سوريا - الجميلية',
                'latitude' => 36.20210411,
                'longitude' => 37.13426044,
                'is_active' => true,
                'is_suspended' => false,
                'financial_limit' => 350000,
            ]);

            // Fill missing profile fields, but do not undo operational changes.
            $defaults = [
                'legal_name' => 'شركة دليلني لخدمات التوصيل',
                'email' => 'ops@dllni-delivery.sy',
                'address' => 'حلب، سوريا - الجميلية',
                'latitude' => 36.20210411,
                'longitude' => 37.13426044,
            ];
            foreach ($defaults as $key => $value) {
                if ($company->{$key} === null || $company->{$key} === '') {
                    $company->{$key} = $value;
                }
            }
            if ($legacy !== null) {
                $company->phone = '+963211123456';
            }
            if ($company->isDirty()) {
                $company->save();
            }

            $owner->assignRole('delivery_company_admin');
            DeliveryCompanyStaff::query()->firstOrCreate(
                ['company_id' => $company->id, 'user_id' => $owner->id],
                ['role_key' => 'admin', 'is_active' => true],
            );

            $driver ??= DeliveryDriver::query()->create([
                'company_id' => $company->id,
                'user_id' => $courier->id,
                'first_name' => 'فادي',
                'phone' => self::DRIVER_PHONE,
                'vehicle_type' => 'motorcycle',
                'plate_number' => 'DEMO-9001',
                'availability_status' => DeliveryDriverAvailabilityStatus::Offline->value,
                'is_active' => true,
                'is_suspended' => false,
                'trust_score' => 100,
                'open_disputes_count' => 0,
            ]);
            foreach (['vehicle_type' => 'motorcycle', 'plate_number' => 'DEMO-9001'] as $key => $value) {
                if ($driver->{$key} === null || $driver->{$key} === '') {
                    $driver->{$key} = $value;
                }
            }
            if ($driver->isDirty()) {
                $driver->save();
            }

            $ledger = app(FinancialLedgerService::class);
            $ledger->accountForCompany($company);
            $ledger->ensureAccount($driver);
        });
    }

    private function isAllowed(): bool
    {
        $environments = ['local', 'testing', 'development', 'dev', 'staging'];

        return in_array(config('app.env'), $environments, true)
            && app()->environment($environments);
    }

    private function account(string $email, string $phone, string $name, string $password, ?UserModuleType $type): User
    {
        $matches = User::query()->where(fn ($query) => $query->where('email', $email)->orWhere('phone', $phone))
            ->lockForUpdate()->get();

        if ($matches->isEmpty()) {
            return User::query()->create([
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'module_type' => $type,
                'password' => Hash::make($password),
                'is_active' => true,
                'email_verified_at' => now(),
                'phone_verified_at' => now(),
            ]);
        }

        $user = $matches->first();
        if ($matches->count() !== 1 || $user->email !== $email || $user->phone !== $phone
            || $user->module_type !== $type
            || ($type === null && $user->roles()->where('name', '!=', 'delivery_company_admin')->exists())
            || ($type !== null && $user->roles()->exists())) {
            throw new RuntimeException('Delivery login fixture identity collision: '.$email);
        }

        // Restore documented fixture credentials without modifying activity or suspension.
        if (! Hash::check($password, $user->password)) {
            $user->password = Hash::make($password);
        }
        $user->email_verified_at ??= now();
        $user->phone_verified_at ??= now();
        if ($user->isDirty()) {
            $user->save();
        }

        return $user;
    }
}
