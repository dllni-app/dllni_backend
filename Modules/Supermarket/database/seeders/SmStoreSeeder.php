<?php

declare(strict_types=1);

namespace Modules\Supermarket\Database\Seeders;

use App\Enums\UserModuleType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Delivery\Database\Seeders\DeliverySeedTarget;
use Modules\Supermarket\Models\SmStore;

final class SmStoreSeeder extends Seeder
{
    public function run(): void
    {
        SmDemoCatalog::load();
        $owner = User::firstOrCreate(
            ['email' => 'supermarket.owner@dllni.sy'],
            [
                'name' => 'مالك السوبرماركت',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
            ]
        );

        $stores = [
            [
                'name' => 'سوبرماركت الأطرش',
                'slug' => 'supermarket-al-atrash',
                'description' => 'مخبوزات ومعلبات ومنتجات تنظيف وألبان وتسالي.',
                'address' => 'حي الفرقان، شارع عبد القادر الصالح، حلب',
                'city' => 'حلب',
                'neighborhood' => 'الفرقان',
                'latitude' => 36.2021,
                'longitude' => 37.1343,
                'phone' => '+963 11 555 3001',
                'email' => 'info@atrash-market.dllni.sy',
                'cover' => 'https://images.unsplash.com/photo-1542838132-92c53300491e?auto=format&fit=crop&w=1400&q=80',
                'logo' => 'https://images.unsplash.com/photo-1521572163474-6864f9cf17ab?auto=format&fit=crop&w=512&q=80',
                'is_featured' => true,
            ],
            [
                'name' => 'سوبرماركت السلطان',
                'slug' => 'supermarket-al-sultan',
                'description' => 'خضار وفواكه وألبان ومنتجات تنظيف وأدوات منزلية.',
                'address' => 'حي الحمدانية، شارع القدس، حلب',
                'city' => 'حلب',
                'neighborhood' => 'الحمدانية',
                'latitude' => 36.1795,
                'longitude' => 37.1082,
                'phone' => '+963 11 555 3002',
                'email' => 'hello@alsultan-market.dllni.sy',
                'cover' => 'https://images.unsplash.com/photo-1516594915697-87eb3b1c14ea?auto=format&fit=crop&w=1400&q=80',
                'logo' => 'https://images.unsplash.com/photo-1556740749-887f6717d7e4?auto=format&fit=crop&w=512&q=80',
                'is_featured' => true,
            ],
            [
                'name' => 'سوبرماركت النور',
                'slug' => 'supermarket-al-noor',
                'description' => 'معلبات ومنتجات تنظيف وألبان وتسالي.',
                'address' => 'السرايا الجديدة، شارع تشرين، حلب',
                'city' => 'حلب',
                'neighborhood' => 'السرايا الجديدة',
                'latitude' => 36.2168,
                'longitude' => 37.1317,
                'phone' => '+963 11 555 3003',
                'email' => 'contact@alnoor-market.dllni.sy',
                'cover' => 'https://images.unsplash.com/photo-1578916171728-46686eac8d58?auto=format&fit=crop&w=1400&q=80',
                'logo' => 'https://images.unsplash.com/photo-1604719312566-8912e9227c6a?auto=format&fit=crop&w=512&q=80',
                'is_featured' => false,
            ],
        ];

        foreach ($stores as $data) {
            SmStore::updateOrCreate(
                ['slug' => $data['slug']],
                [
                    'owner_user_id' => $owner->id,
                    'name' => $data['name'],
                    'description' => $data['description'],
                    'address' => $data['address'],
                    'city' => $data['city'] ?? null,
                    'neighborhood' => $data['neighborhood'] ?? null,
                    'latitude' => $data['latitude'],
                    'longitude' => $data['longitude'],
                    'phone' => $data['phone'],
                    'email' => $data['email'],
                    'cover' => SmDemoCatalog::storeImage($data['slug'], 'cover'),
                    'logo' => SmDemoCatalog::storeImage($data['slug'], 'logo'),
                    'average_rating' => fake()->randomFloat(2, 4.0, 4.9),
                    'total_reviews' => fake()->numberBetween(30, 400),
                    'trust_score' => fake()->numberBetween(80, 100),
                    'is_active' => true,
                    'is_featured' => $data['is_featured'],
                ]
            );
        }
        if (DeliverySeedTarget::isDemo()) {
            $this->ensureDeliveryDemoStore();
        }
    }

    public const DELIVERY_DEMO_STORE_SLUG = 'seller-supermarket-bustan-market';

    /** A distinct local demo merchant, never a duplicate of an existing store. */
    public function ensureDeliveryDemoStore(): SmStore
    {
        DeliverySeedTarget::assertDemo();
        $owner = User::query()->firstOrCreate(
            ['email' => 'bustan-market-owner@example.invalid'],
            ['name' => 'سامر الخطيب', 'password' => Hash::make(Str::random(48)), 'is_active' => true,
                'email_verified_at' => now(), 'phone' => '+963000009001',
                'module_type' => UserModuleType::SupermarketSeller],
        );
        return SmStore::query()->firstOrCreate(['slug' => self::DELIVERY_DEMO_STORE_SLUG], [
            'owner_user_id' => $owner->id,
            'name' => 'أسواق البستان',
            'description' => 'متجر حي متخصص بالمواد الغذائية اليومية والمنتجات المنزلية.',
            'address' => 'حي الميدان، حلب',
            'city' => 'حلب', 'neighborhood' => 'الميدان',
            'latitude' => 36.2203, 'longitude' => 37.1597,
            'phone' => '+963000009002', 'email' => 'bustan-market@example.invalid',
            'cover' => SmDemoCatalog::storeImage(self::DELIVERY_DEMO_STORE_SLUG, 'cover'),
            'logo' => SmDemoCatalog::storeImage(self::DELIVERY_DEMO_STORE_SLUG, 'logo'),
            'is_active' => true, 'is_featured' => false,
        ]);
    }
}
