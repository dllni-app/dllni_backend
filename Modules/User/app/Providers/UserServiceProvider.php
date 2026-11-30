<?php

declare(strict_types=1);

namespace Modules\User\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\User\Observers\CleaningBookingPreferredWorkerEligibilityObserver;
use Modules\User\Services\SmsOtp\NullSmsOtpProvider;
use Modules\User\Services\SmsOtp\SmsOtpProvider;
use Nwidart\Modules\Traits\PathNamespace;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class UserServiceProvider extends ServiceProvider
{
    use PathNamespace;

    protected string $name = 'User';

    protected string $nameLower = 'user';

    public function boot(): void
    {
        CleaningBooking::observe(CleaningBookingPreferredWorkerEligibilityObserver::class);

        $this->registerCommands();
        $this->registerCommandSchedules();
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->name, 'database/migrations'));
    }

    public function register(): void
    {
        $this->app->bind(SmsOtpProvider::class, NullSmsOtpProvider::class);
        $this->app->scoped(\Modules\User\Services\CommercePaymentAdmission::class);
        foreach (['restaurant', 'supermarket'] as $section) {
            $this->app->bind('customer-payment.domain.'.$section, fn ($app) => $app->makeWith(
                \Modules\User\Services\CommercePaymentDomain::class, ['section' => $section],
            ));
        }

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
    }

    public function provides(): array
    {
        return [];
    }

    public function registerCommands(): void {}

    public function registerCommandSchedules(): void {}

    public function registerConfig(): void
    {
        $configPath = module_path($this->name, config('modules.paths.generator.config.path'));

        if (! is_dir($configPath)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configPath));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $config = str_replace($configPath.DIRECTORY_SEPARATOR, '', $file->getPathname());
            $configKey = str_replace([DIRECTORY_SEPARATOR, '.php'], ['.', ''], $config);
            $segments = explode('.', $this->nameLower.'.'.$configKey);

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

    public function merge_config_from(string $path, string $key): void
    {
        $existing = config($key, []);
        $moduleConfig = require $path;

        config([$key => array_replace_recursive($existing, $moduleConfig)]);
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
