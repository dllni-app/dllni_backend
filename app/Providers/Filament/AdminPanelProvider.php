<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Pages\CleaningOverview;
use App\Http\Middleware\SetCleaningAdminLocale;
use App\Support\Filament\AlnadhaTheme;
use App\Support\Filament\RestaurantHomePanelBootstrap;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AdminPanelProvider extends PanelProvider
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
        // Filament's numeric() defaults to app.locale (ar) unless the table
        // explicitly overrides it. Configure all admin tables at the source.
        Table::configureUsing(static fn (Table $table): Table => $table->defaultNumberLocale('en'));

        $vite = app(Vite::class);
        $hasViteAssets = $vite->isRunningHot() || $vite->manifestHash() !== null;

        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->spa()
            ->font(AlnadhaTheme::FONT)
            ->colors(AlnadhaTheme::colors());

        if ($hasViteAssets) {
            $panel->viteTheme('resources/css/filament/alnadha/theme.css');
        }

        return $panel
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->navigationGroups([
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::home())->collapsible(false),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::restaurants())->collapsed(),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::supermarkets())->collapsed(),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::cleaning())->collapsed(),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::delivery())->collapsed(),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::finance())->collapsed(),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::support())->collapsed(),
                NavigationGroup::make(\App\Filament\Support\AdminNavigationGroup::general())->collapsed(),
            ])
            ->renderHook(
                PanelsRenderHook::PAGE_SUB_NAVIGATION_TOP_AFTER,
                fn () => view('filament.cleaning-admin.booking-definition-tabs'),
                scopes: [
                    \App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource::class,
                    \App\Filament\Resources\CleaningRoomTypes\CleaningRoomTypeResource::class,
                    \App\Filament\Resources\CleaningEventTypes\CleaningEventTypeResource::class,
                ],
            )
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): HtmlString => $this->forceLatinDigitsScript(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): HtmlString => $this->sidebarDefaultsScript(),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): HtmlString => $this->alertSoundPoller(),
            )
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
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
                SetCleaningAdminLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * Initialize native Filament group preferences before its persisted Alpine
     * store starts, including when the first visited page is the login screen.
     * Preserve explicit user choices (even an intentionally empty array).
     */
    private function sidebarDefaultsScript(): HtmlString
    {
        $defaults = collect(filament()->getCurrentPanel()?->getNavigationGroups() ?? [])
            ->filter(fn ($group): bool => $group instanceof NavigationGroup && $group->isCollapsed())
            ->map(fn (NavigationGroup $group): string => (string) $group->getLabel())
            ->values()
            ->all();
        $json = \Illuminate\Support\Js::from($defaults)->toHtml();

        return new HtmlString(<<<HTML
            <script>
                (() => {
                    const defaults = {$json};
                    const key = 'filament:sidebar:collapsed_groups';
                    const read = () => {
                        try {
                            const groups = JSON.parse(localStorage.getItem(key));
                            return Array.isArray(groups) ? groups : null;
                        } catch {
                            return null;
                        }
                    };
                    try {
                        if (read() === null) localStorage.setItem(key, JSON.stringify(defaults));
                    } catch {}
                    document.addEventListener('alpine:init', () => {
                        queueMicrotask(() => {
                            const sidebar = window.Alpine?.store('sidebar');
                            if (sidebar && !Array.isArray(sidebar.collapsedGroups)) {
                                sidebar.collapsedGroups = read() ?? defaults;
                            }
                        });
                    }, { once: true });
                })();
            </script>
            HTML);
    }

    /**
     * Play notification/alarm sounds on the dashboard for admins who can access
     * the cleaning section, whenever a new SOS, deposit-critical, or cleaning
     * booking dashboard notification arrives.
     */
    private function alertSoundPoller(): HtmlString
    {
        if (! CleaningOverview::canAccess()) {
            return new HtmlString('');
        }

        return new HtmlString(view('filament.admin.hard-alarm-banner')->render());
    }

    /**
     * Force client-side Intl formatting (charts, widgets, JS-rendered dates/numbers)
     * to use Latin digits (0-9) instead of Arabic-Indic digits under the ar locale,
     * while keeping Arabic text.
     */
    private function forceLatinDigitsScript(): HtmlString
    {
        return new HtmlString(<<<'HTML'
        <script>
            (function () {
                const withLatin = (options) => {
                    const merged = options ? Object.assign({}, options) : {};
                    if (!merged.numberingSystem) {
                        merged.numberingSystem = 'latn';
                    }
                    return merged;
                };

                const patchIntl = (name) => {
                    const Original = Intl[name];
                    if (typeof Original !== 'function') {
                        return;
                    }
                    const Patched = function (locales, options) {
                        return new Original(locales, withLatin(options));
                    };
                    Patched.prototype = Original.prototype;
                    Patched.supportedLocalesOf = Original.supportedLocalesOf;
                    Intl[name] = Patched;
                };

                patchIntl('NumberFormat');
                patchIntl('DateTimeFormat');

                const patchToLocale = (target, method) => {
                    const original = target[method];
                    if (typeof original !== 'function') {
                        return;
                    }
                    target[method] = function (locales, options) {
                        return original.call(this, locales, withLatin(options));
                    };
                };

                patchToLocale(Number.prototype, 'toLocaleString');
                patchToLocale(Date.prototype, 'toLocaleString');
                patchToLocale(Date.prototype, 'toLocaleDateString');
                patchToLocale(Date.prototype, 'toLocaleTimeString');

                // Filament numeric table columns explicitly use the English locale.
                // Avoid a document-wide MutationObserver: it re-traversed entire
                // Livewire table fragments on every update and slowed navigation.
            })();
        </script>
        HTML);
    }
}
