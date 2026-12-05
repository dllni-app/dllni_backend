<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Support\Filament\AlnadhaTheme;
use App\Support\Filament\RestaurantHomePanelBootstrap;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class CompanyPanelProvider extends PanelProvider
{
    public function register(): void
    {
        if (RestaurantHomePanelBootstrap::shouldSkip($this->app)) {
            return;
        }

        parent::register();
    }

    public function panel(Panel $panel): Panel
    {
        $vite = app(Vite::class);
        $hasViteAssets = $vite->isRunningHot() || $vite->manifestHash() !== null;

        $panel = $panel
            ->id('company')
            ->path('company')
            ->login()
            ->spa()
            ->font(AlnadhaTheme::FONT)
            ->colors(AlnadhaTheme::colors());

        if ($hasViteAssets) {
            $panel->viteTheme('resources/css/filament/alnadha/theme.css');
        }

        return $panel
            ->discoverResources(in: app_path('Filament/Company/Resources'), for: 'App\\Filament\\Company\\Resources')
            ->discoverPages(in: app_path('Filament/Company/Pages'), for: 'App\\Filament\\Company\\Pages')
            ->discoverWidgets(in: app_path('Filament/Company/Widgets'), for: 'App\\Filament\\Company\\Widgets')
            ->navigationGroups([
                NavigationGroup::make(fn (): string => __('delivery_company.nav_groups.dashboard')),
                NavigationGroup::make(fn (): string => __('delivery_company.nav_groups.operations')),
                NavigationGroup::make(fn (): string => __('delivery_company.nav_groups.financial')),
                NavigationGroup::make(fn (): string => __('delivery_company.nav_groups.support')),
                NavigationGroup::make(fn (): string => __('delivery_company.nav_groups.management')),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
