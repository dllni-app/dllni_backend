<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Permissions\RestaurantOwnerEmployeePermissionsSeeder;
use Database\Seeders\Permissions\SupermarketOwnerEmployeePermissionsSeeder;
use Database\Seeders\Permissions\WorkerCompliancePermissionsSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Database\Seeders\CleaningBannerSeeder;
use Modules\Cleaning\Database\Seeders\CleaningBookingSeeder;
use Modules\Cleaning\Database\Seeders\CleaningCatalogScenarioSeeder;
use Modules\Cleaning\Database\Seeders\CleaningV3InventoryDemoSeeder;
use Modules\Cleaning\Database\Seeders\CleaningV3InventoryBookingDemoSeeder;
use Modules\Cleaning\Database\Seeders\CleaningOperationalScenarioSeeder;
use Modules\Cleaning\Database\Seeders\CleaningWorkerArabicDataSeeder;
use Modules\Cleaning\Database\Seeders\CleaningWorkerExtensionScenarioSeeder;
use Modules\Cleaning\Database\Seeders\EventBookingSeeder;
use Modules\Delivery\Database\Seeders\DeliveryModuleDataSeeder;
use Modules\Delivery\Database\Seeders\DeliveryPermissionsSeeder;
use Modules\Delivery\Database\Seeders\DeliverySeedTarget;
use Modules\Resturants\Database\Seeders\RestaurantSeeder;
use Modules\Supermarket\Database\Seeders\SupermarketDatabaseSeeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Refuse repeat initialization before any catalogue/price normalization
        // can touch an already populated business demo database.
        if (DeliverySeedTarget::isDemo()) {
            DeliverySeedTarget::assertFreshDemo();
        }
        $this->call([
            WorkerCompliancePermissionsSeeder::class,
            DashboardPermissionsSeeder::class,
            DeliveryPermissionsSeeder::class,
            RestaurantOwnerEmployeePermissionsSeeder::class,            SupermarketOwnerEmployeePermissionsSeeder::class,
            TeamRoleTemplatesSeeder::class,

            AdminUserSeeder::class,
            VerifiedUserSeeder::class,

            BaselineConfigurationSeeder::class,
        ]);

        if ($this->shouldSeedDemoData()) {
            $this->call($this->demoSeeders());

            if (filter_var((string) env('AI_DEV_DATASET', false), FILTER_VALIDATE_BOOL)) {
                $this->call([
                    AiDevelopmentDataSeeder::class,
                ]);
            }

            $this->call(CleaningDemoBookingPriceNormalizer::class);
            $this->call(CleaningReviewHistorySeeder::class);
        }

        $this->call(SyrianPoundSeedPriceNormalizer::class);
        if (CleaningV3InventoryDemoSeeder::isTarget()) {
            $this->call(CleaningV3InventoryDemoSeeder::class);
            $this->call(CleaningV3InventoryBookingDemoSeeder::class);
        }
        if (DeliverySeedTarget::isDemo()) {
            $this->call(DeliveryModuleDataSeeder::class);
        }
    }

    /**
     * Demo data is enabled only outside the production environment.
     *
     * @return array<int, class-string>
     */
    private function demoSeeders(): array
    {
        $db = DB::connection();
        $local = app()->environment('local')
            && in_array((string) $db->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true);
        $isolatedTest = app()->environment('testing')
            && $db->getDriverName() === 'sqlite'
            && $db->getDatabaseName() === ':memory:';

        return [
            RequestedTestUsersSeeder::class,
            CleaningSupervisorSeeder::class,
            CleaningWorkersSeeder::class,
            CleaningWorkerAndSellerSeeder::class,
            WorkerUserSeeder::class,
            MasterProductSeeder::class,
            RecipeSeeder::class,
            WorkerSeeder::class,
            WorkerFinancialTypeScenarioSeeder::class,
            CleaningBannerSeeder::class,
            RestaurantSeeder::class,
            CleaningCatalogScenarioSeeder::class,
            CleaningBookingSeeder::class,
            CleaningWorkerArabicDataSeeder::class,
            CleaningWorkerExtensionScenarioSeeder::class,
            EventBookingSeeder::class,
            ...($local ? [CleaningOperationalScenarioSeeder::class] : []),
            ...($local || $isolatedTest ? [WorkerOrderJourneySeeder::class] : []),
            SupermarketDatabaseSeeder::class,
            MarketingOfferSeeder::class,
            UserAppScenarioSeeder::class,
            CleaningConnectedDemoSeeder::class,
            ...($local && $db->getDriverName() === 'mysql' ? [CleaningIndependentOrdersSeeder::class] : []),
            PlatformCouponDemoSeeder::class,
        ];
    }

    private function shouldSeedDemoData(): bool
    {
        return config('app.env') !== 'production';
    }
}
