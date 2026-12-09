<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Seeders;

use App\Enums\UserModuleType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Services\FinancialLedgerService;
use RuntimeException;

/** Upgrade the original isolated business demo without recreating any journeys. */
final class DeliveryBusinessDemoLoginUpgradeSeeder extends Seeder
{
    public function run(): void
    {
        DeliverySeedTarget::assertDemo();
        if (config('app.env') !== 'local') {
            throw new RuntimeException('The business demo login upgrade is local only.');
        }

        DB::transaction(function (): void {
            $owner = $this->resolveFixtureUser(
                'delivery-demo-owner-1@example.invalid',
                DeliveryCompanyLoginSeeder::OWNER_EMAIL,
                DeliveryCompanyLoginSeeder::OWNER_PHONE,
            );
            $courier = $this->resolveFixtureUser(
                'delivery-demo-driver-1-1@example.invalid',
                DeliveryCompanyLoginSeeder::DRIVER_EMAIL,
                DeliveryCompanyLoginSeeder::DRIVER_PHONE,
            );

            $company = DeliveryCompany::query()->where('owner_user_id', $owner->id)->lockForUpdate()->sole();
            $driver = DeliveryDriver::query()->where('user_id', $courier->id)->lockForUpdate()->sole();
            if ($company->name !== 'دليلني للتوصيل السريع'
                || (int) $driver->company_id !== (int) $company->id
                || ! $owner->hasRole('delivery_company_admin')
                || $owner->roles()->where('name', '!=', 'delivery_company_admin')->exists()
                || ! $company->staff()->where('user_id', $owner->id)->where('role_key', 'admin')->where('is_active', true)->exists()
                || $owner->module_type !== null
                || $courier->module_type !== UserModuleType::DeliveryDriver
                || $courier->roles()->exists()
                || ! $owner->is_active || ! $courier->is_active
                || ! $company->is_active || ! $driver->is_active) {
                throw new RuntimeException('The isolated company or courier does not match the expected business fixture.');
            }

            $this->updateIdentity($owner, DeliveryCompanyLoginSeeder::OWNER_EMAIL, DeliveryCompanyLoginSeeder::OWNER_PHONE, DeliveryCompanyLoginSeeder::OWNER_PASSWORD);
            $this->updateIdentity($courier, DeliveryCompanyLoginSeeder::DRIVER_EMAIL, DeliveryCompanyLoginSeeder::DRIVER_PHONE, DeliveryCompanyLoginSeeder::DRIVER_PASSWORD);

            $company->forceFill([
                'phone' => '+963211123456',
                'email' => 'ops@dllni-delivery.sy',
            ])->save();
            $driver->forceFill(['phone' => DeliveryCompanyLoginSeeder::DRIVER_PHONE])->save();

            $ledger = app(FinancialLedgerService::class);
            $ledger->ensureAccount($company);
            $ledger->ensureAccount($driver);
        });
    }

    private function resolveFixtureUser(string $legacyEmail, string $email, string $phone): User
    {
        $matches = User::query()
            ->where(fn ($query) => $query->whereIn('email', [$legacyEmail, $email])->orWhere('phone', $phone))
            ->lockForUpdate()->get();

        if ($matches->count() !== 1) {
            throw new RuntimeException('Missing or conflicting isolated delivery fixture: '.$email);
        }

        $user = $matches->sole();
        if (! in_array($user->email, [$legacyEmail, $email], true)
            || ($user->email === $email && $user->phone !== $phone)) {
            throw new RuntimeException('Conflicting isolated delivery fixture identity: '.$email);
        }

        return $user;
    }

    private function updateIdentity(User $user, string $email, string $phone, string $password): void
    {
        $user->email = $email;
        $user->phone = $phone;
        $user->email_verified_at ??= now();
        $user->phone_verified_at ??= now();
        if (! Hash::check($password, $user->password)) {
            $user->password = Hash::make($password);
        }
        if ($user->isDirty()) {
            $user->save();
        }
    }
}
