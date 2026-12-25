<?php

declare(strict_types=1);

namespace Modules\Cleaning\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Cleaning\Console\DeleteCleaningOrdersCommand;
use Modules\Cleaning\Console\DispatchDueCleaningBookingNotificationsCommand;
use Modules\Cleaning\Console\PurgeWorkerComplianceSamplesCommand;
use Modules\Cleaning\Console\ReconcileWorkerComplianceSamplesCommand;
use Modules\Cleaning\Console\RepairCleaningCouponPricingCommand;
use Modules\Cleaning\Console\RepairInclusiveCouponBookingCommand;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Observers\CleaningAgentBOperationalObserver;
use Modules\Cleaning\Observers\CleaningCustomerPricingObserver;
use Nwidart\Modules\Traits\PathNamespace;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class CleaningServiceProvider extends ServiceProvider
{
    use PathNamespace;

    protected string $name = 'Cleaning';

    protected string $nameLower = 'cleaning';

    public function boot(): void
    {
        CleaningBooking::observe(CleaningCustomerPricingObserver::class);
        CleaningBooking::observe(CleaningAgentBOperationalObserver::class);

        $this->registerCommands();
        $this->registerCommandSchedules();
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->name, 'database/migrations'));
    }

    public function register(): void
    {
        $this->app->singleton(\Modules\Cleaning\Services\CleaningPaymentDomain::class);
        $this->app->scoped(\Modules\Cleaning\Services\CleaningV3AdminBookingDetailsPresenter::class);
        $this->app->bind('customer-payment.domain.cleaning', fn ($app) => $app->make(\Modules\Cleaning\Services\CleaningPaymentDomain::class));
        $this->app->bind(\Modules\Cleaning\Services\CleaningV3ReleaseReadiness::class,
            \Modules\Cleaning\Services\CleaningV3ReleaseReadinessAuditService::class);
        $this->app->register(EventServiceProvider::class);
        $this->app->register(RouteServiceProvider::class);
    }

    public function registerTranslations(): void
    {
        $langPath = resource_path('lang/modules/'.$this->nameLower);

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, $this->nameLower);
            $this->loadJsonTranslationsFrom($langPath);
        } else {
            $this->loadTranslationsFrom(module_path($this->name, 'lang'), $this->nameLower);
            $this->loadJsonTranslationsFrom(module_path($this->name, 'lang'));
        }
    }

    public function registerViews(): void
    {
        $viewPath = resource_path('views/modules/'.$this->nameLower);
        $sourcePath = module_path($this->name, 'resources/views');

        if (is_dir($sourcePath)) {
            $this->publishes([$sourcePath => $viewPath], ['views', $this->nameLower.'-module-views']);
        }

        $paths = $this->getPublishableViewPaths();
        if (is_dir($sourcePath)) {
            $paths[] = $sourcePath;
        }

        if ($paths !== []) {
            $this->loadViewsFrom($paths, $this->nameLower);
        }

        Blade::componentNamespace(config('modules.namespace').'\\'.$this->name.'\\View\\Components', $this->nameLower);
    }

    public function provides(): array
    {
        return [];
    }

    public function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            DeleteCleaningOrdersCommand::class,
            DispatchDueCleaningBookingNotificationsCommand::class,
            PurgeWorkerComplianceSamplesCommand::class,
            ReconcileWorkerComplianceSamplesCommand::class,
            RepairCleaningCouponPricingCommand::class,
            RepairInclusiveCouponBookingCommand::class,
        ]);
    }

    public function registerCommandSchedules(): void
    {
        Schedule::command('cleaning:dispatch-due-action-notifications')
            ->everyMinute()
            ->withoutOverlapping(5);

        Schedule::command('cleaning:purge-compliance-samples')
            ->everyMinute()
            ->withoutOverlapping(5);

        Schedule::command('cleaning:reconcile-worker-compliance-samples')
            ->everyMinute()
            ->withoutOverlapping(5);
    }

    public function registerConfig(): void
    {
        $configPath = module_path($this->name, config('modules.paths.generator.config.path'));

        if (is_dir($configPath)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configPath));

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $config = str_replace($configPath.DIRECTORY_SEPARATOR, '', $file->getPathname());
                    $config_key = str_replace([DIRECTORY_SEPARATOR, '.php'], ['.', ''], $config);
                    $segments = explode('.', $this->nameLower.'.'.$config_key);

                    $normalized = [];
                    foreach ($segments as $segment) {
                        if (end($normalized) !== $segment) {
                            $normalized[] = $segment;
                        }
                    }

                    $key = ($config === 'config.php') ? $this->nameLower : implode('.', $normalized);

                    $this->publishes([$file->getPathname() => config_path($config)], 'config');
                    $this->merge_config_from($file->getPathname(), $key);
                }
            }
        }
    }

    public function merge_config_from(string $path, string $key): void
    {
        $existing = config($key, []);
        $module_config = require $path;

        config([$key => array_replace_recursive($existing, $module_config)]);
    }

    private function getPublishableViewPaths(): array
    {
        $paths = [];
        foreach (config('view.paths') as $path) {
            if (is_dir($path.'/modules/'.$this->nameLower)) {
                $paths[] = $path.'/modules/'.$this->nameLower;
            }
        }

        return $paths;
    }
}
