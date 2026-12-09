<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserModuleType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Delivery\Database\Seeders\DeliveryCompanyLoginSeeder;
use Modules\Delivery\Database\Seeders\DeliverySeedTarget;

final class RequestedTestUsersSeeder extends Seeder
{
    /**
     * @var array<int, array{name: string, phone: string, email: string, password: string, module_type: UserModuleType|null}>
     */
    private const USERS = [
        [
            'name' => 'سليم حمدان',
            'phone' => '+963944100001',
            'email' => 'cleaning.worker@dllni.sy',
            'password' => 'password',
            'module_type' => UserModuleType::CleaningWorker,
        ],
        [
            'name' => 'ميساء منصور',
            'phone' => '+963944100002',
            'email' => 'seller@dllni.sy',
            'password' => 'password',
            'module_type' => UserModuleType::RestaurantSeller,
        ],
        [
            'name' => 'نادر الأطرش',
            'phone' => '+963944100003',
            'email' => 'supermarket.seller@dllni.sy',
            'password' => 'password',
            'module_type' => UserModuleType::SupermarketSeller,
        ],
    ];

    public function run(): void
    {
        foreach (self::USERS as $profile) {
            User::updateOrCreate(
                ['phone' => $profile['phone']],
                [
                    'name' => $profile['name'],
                    'email' => $profile['email'],
                    'module_type' => $profile['module_type']?->value,
                    'password' => bcrypt($profile['password']),
                    'phone_verified_at' => now(),
                    'email_verified_at' => now(),
                    'is_active' => true,
                ],
            )->fresh();
        }

        if (! DeliverySeedTarget::isDemo()) {
            $this->call(DeliveryCompanyLoginSeeder::class);
        }
    }
}
