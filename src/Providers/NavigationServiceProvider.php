<?php

declare(strict_types=1);

namespace Capell\Navigation\Providers;

use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Enums\SchemaExtenderEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\Install\RegisterCommandsInCurrentProcessAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Contracts\SiteSpec\SiteSpecExporter;
use Capell\Core\Data\BlueprintSubjectDescriptorData;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Data\VendorAssetData;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Events\SiteReplicated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\ContentGraph\ContentGraphRegistry;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\Frontend\Contracts\ApplicationNavigationResolver;
use Capell\Frontend\Contracts\FrontendRuntimeManifestContributor;
use Capell\Frontend\Data\RenderHookContributionData;
use Capell\Frontend\Enums\CacheEnum as FrontendCacheEnum;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Navigation\Actions\ApplyNavigationSiteSpecAction;
use Capell\Navigation\Actions\BuildNavigationRenderModelAction;
use Capell\Navigation\Actions\BuildPageNavigationReferencesAction;
use Capell\Navigation\Actions\ExportNavigationSiteSpecAction;
use Capell\Navigation\Adapters\ApplicationNavigationResolverAdapter;
use Capell\Navigation\Adapters\NavigationNamesResolverAdapter;
use Capell\Navigation\Adapters\NavigationPageSyncerAdapter;
use Capell\Navigation\Console\Commands\DemoCommand;
use Capell\Navigation\Console\Commands\SeedNavigationScreenshotFixtureCommand;
use Capell\Navigation\Console\Commands\SetupCommand;
use Capell\Navigation\Contracts\NavigationNamesResolver;
use Capell\Navigation\Contracts\NavigationPageSyncer;
use Capell\Navigation\Enums\HeaderNavigationBreakpoint;
use Capell\Navigation\Enums\NavigationConfiguratorTypeEnum;
use Capell\Navigation\Filament\Extenders\NavigationNewPageFormExtender;
use Capell\Navigation\Filament\Extenders\NavigationPageSchemaExtender;
use Capell\Navigation\Filament\Extenders\NavigationSiteExtender;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Listeners\ReplicateSiteNavigationsListener;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Observers\NavigationObserver;
use Capell\Navigation\Policies\NavigationPolicy;
use Capell\Navigation\Support\ContentGraph\NavigationContentGraphExtractor;
use Capell\Navigation\Support\NavigationFrontendRuntimeManifestContributor;
use Capell\Navigation\Support\NavigationNamesResolver as ConcreteNavigationNamesResolver;
use Capell\Navigation\Support\RenderHooks\RegisterFoundationHeaderNavigationHook;
use Capell\Navigation\View\Composers\NavigationRenderModelComposer;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Override;

final class NavigationServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    private const string EventListenersRegisteredFlag = 'capell.navigation.event-listeners-registered';

    private const string SiteSpecApplierRegisteredFlag = 'capell.navigation.site-spec-applier-registered';

    public static string $packageName = 'capell-app/navigation';

    #[Override]
    public function register(): void
    {

        $this->app->register(ConsoleServiceProvider::class);

        $this->registerContentGraphExtractors();
        $commands = [DemoCommand::class, SetupCommand::class];
        $this->commands($commands);
        if ($this->app->runningInConsole() && $this->app->isBooted()) {
            RegisterCommandsInCurrentProcessAction::run($commands);
        }

        $this->registerInstalledRuntime(self::$packageName, 'runtime');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SeedNavigationScreenshotFixtureCommand::class]);
            if ($this->app->isBooted()) {
                RegisterCommandsInCurrentProcessAction::run([SeedNavigationScreenshotFixtureCommand::class]);
            }
        }
    }

    public function registerInstalledPackage(): void
    {
        $this->app->make(InstalledRuntimeLifecycle::class)->refresh(self::$packageName);

        if (CapellCore::isPackageEnabled(self::$packageName) && $this->app->bound(RenderHookRegistry::class)) {
            $this->registerFrontendRenderHooksForRegistry($this->app->make(RenderHookRegistry::class));
        }
    }

    protected function bootInstalledRuntime(): void
    {
        $this
            ->registerServices()
            ->registerSchemaExtenders()
            ->registerResources()
            ->registerPageTypes()
            ->registerModels()
            ->registerConfigurators()
            ->registerFrontendRenderHooks(force: true)
            ->registerPackageAssets()
            ->registerBladeComponents()
            ->registerFrontendRuntimeManifestContributors()
            ->registerPolicies()
            ->registerRelationships()
            ->registerEventListeners();
    }

    private function isPackageInstalled(): bool
    {
        return CapellCore::isPackageInstalled(self::$packageName);
    }

    private function registerServices(): self
    {
        if (! $this->app->bound(self::SiteSpecApplierRegisteredFlag)) {
            $this->app->singleton(ApplyNavigationSiteSpecAction::class);
            $this->app->tag([ApplyNavigationSiteSpecAction::class], SiteSpecApplier::TAG);
            $this->app->singleton(ExportNavigationSiteSpecAction::class);
            $this->app->tag([ExportNavigationSiteSpecAction::class], SiteSpecExporter::TAG);
            $this->app->instance(self::SiteSpecApplierRegisteredFlag, true);
        }

        // Core asks this in the box that deletes pages. A Core that does not know it yet never does.
        // A menu kept in several languages is one menu, as under In menus in the page editor.
        $this->app->instance('capell.admin.menus-linking-to-pages', static fn (array $pages): int => collect($pages)
            ->whereInstanceOf(Pageable::class)
            ->flatMap(static fn (Pageable $page): Collection => BuildPageNavigationReferencesAction::run($page)
                ->map(static fn (Navigation $menu): string => ($menu->site_id ?? 'global') . '|' . $menu->key))
            ->unique()
            ->count());
        $this->app->singleton(NavigationPageSyncer::class, NavigationPageSyncerAdapter::class);
        $this->app->singleton(NavigationNamesResolver::class, NavigationNamesResolverAdapter::class);
        $this->app->singleton(ApplicationNavigationResolver::class, ApplicationNavigationResolverAdapter::class);
        $this->app->singleton(
            ConcreteNavigationNamesResolver::class,
            fn (Application $app): ConcreteNavigationNamesResolver => new ConcreteNavigationNamesResolver(
                $app->make(Factory::class)->store(),
            ),
        );

        return $this;
    }

    private function registerSchemaExtenders(): self
    {
        $this->registerSchemaExtender(SchemaExtenderEnum::Page->value, NavigationPageSchemaExtender::class);
        $this->registerSchemaExtender(SchemaExtenderEnum::Site->value, NavigationSiteExtender::class);
        if (! $this->app->bound(NavigationNewPageFormExtender::class)) {
            $this->registerSchemaExtender(NewPageFormExtender::TAG, NavigationNewPageFormExtender::class);
        }

        return $this;
    }

    private function registerResources(): self
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: NavigationResource::class,
            group: 'Navigation',
        ));

        return $this;
    }

    private function registerPageTypes(): self
    {
        $type = new PageTypeData(
            name: 'navigation',
            model: Navigation::class,
            label: 'Navigation',
        );

        resolve(PackageSurfaceRegistrar::class)->pageType($type);
        CapellCore::registerPageType($type);
        // Navigation blueprints are stored with this subject key; without it the Blueprints list calls them unavailable.
        resolve(PackageSurfaceRegistrar::class)->blueprintSubject(new BlueprintSubjectDescriptorData(
            key: 'navigation',
            label: 'Navigation',
            modelClass: Navigation::class,
            ownerPackage: self::$packageName,
            groups: [BlueprintGroupEnum::Default],
        ));

        return $this;
    }

    private function registerModels(): self
    {
        resolve(PackageSurfaceRegistrar::class)->models([Navigation::class]);
        CapellCore::registerModels([Navigation::class]);

        return $this;
    }

    private function registerConfigurators(): self
    {
        foreach (NavigationConfiguratorTypeEnum::getAllConfigurators() as $type => $configurators) {
            foreach ($configurators as $configuratorClass) {
                CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
                    class: $configuratorClass,
                    group: $type,
                    name: $configuratorClass::getKey(),
                ));
            }
        }

        return $this;
    }

    private function registerPackageAssets(): self
    {
        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindSource('resources/views/**/*.blade.php', self::$packageName),
        );
        // The header's responsive utility classes are built in this enum, not in a view.
        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindSource('src/Enums/HeaderNavigationBreakpoint.php', self::$packageName),
        );

        // The menu editor's own rows. `filament:assets` publishes it, so no stylesheet has to be built.
        if (class_exists(CapellAdmin::class)) {
            FilamentAsset::register([Css::make('menu-items', __DIR__ . '/../../resources/css/menu-items.css')], package: self::$packageName);
        }

        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-navigation');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell-navigation');
        View::composer([
            'capell-navigation::components.breadcrumbs',
            'capell-navigation::components.header.navigation',
            'capell-navigation::components.menu',
        ], NavigationRenderModelComposer::class);

        return $this;
    }

    private function registerBladeComponents(): self
    {
        Blade::componentNamespace('Capell\\Navigation\\View\\Components', 'capell-navigation');

        return $this;
    }

    private function registerFrontendRuntimeManifestContributors(): self
    {
        $this->app->tag([NavigationFrontendRuntimeManifestContributor::class], FrontendRuntimeManifestContributor::TAG);

        return $this;
    }

    private function registerFrontendRenderHooks(bool $force = false): self
    {
        $this->app->afterResolving(
            RenderHookRegistry::class,
            fn (RenderHookRegistry $registry): mixed => $this->registerFrontendRenderHooksForRegistry($registry, $force),
        );

        if (! $force && ! $this->isPackageInstalled()) {
            return $this;
        }

        if ($force && ! $this->app->bound(RenderHookRegistry::class)) {
            $this->app->singleton(RenderHookRegistry::class);
        }

        if ($this->app->bound(RenderHookRegistry::class)) {
            $this->registerFrontendRenderHooksForRegistry($this->app->make(RenderHookRegistry::class), $force);
        }

        if (! $this->app->bound(FrontendHookRegistrar::class)) {
            return $this;
        }

        $registrar = $this->app->make(FrontendHookRegistrar::class);
        $defaultHook = new RegisterFoundationHeaderNavigationHook;
        $foundationHook = new RegisterFoundationHeaderNavigationHook(HeaderNavigationBreakpoint::Xl);

        $registrar->contribute(
            location: RenderHookLocation::HeaderAfter,
            extension: $defaultHook,
            owner: self::$packageName,
            key: 'foundation-header-navigation-default',
            scenario: RegisterFoundationHeaderNavigationHook::DefaultScenario,
            target: RegisterFoundationHeaderNavigationHook::Target,
            cacheSafe: true,
        );

        $registrar->contribute(
            location: RenderHookLocation::HeaderAfter,
            extension: $foundationHook,
            owner: self::$packageName,
            key: 'foundation-header-navigation-foundation',
            scenario: RegisterFoundationHeaderNavigationHook::FoundationScenario,
            target: RegisterFoundationHeaderNavigationHook::Target,
            cacheSafe: true,
        );

        return $this;
    }

    /**
     * @param  RenderHookRegistry<RenderHookContext>  $registry
     */
    private function registerFrontendRenderHooksForRegistry(RenderHookRegistry $registry, bool $force = false): self
    {
        if (! $force && ! $this->isPackageInstalled()) {
            return $this;
        }

        $defaultHook = new RegisterFoundationHeaderNavigationHook;
        $foundationHook = new RegisterFoundationHeaderNavigationHook(HeaderNavigationBreakpoint::Xl);

        $registry->contribute(RenderHookContributionData::extension(
            location: RenderHookLocation::HeaderAfter,
            extension: $defaultHook,
            owner: self::$packageName,
            key: 'foundation-header-navigation-default',
            scenario: RegisterFoundationHeaderNavigationHook::DefaultScenario,
            target: RegisterFoundationHeaderNavigationHook::Target,
            cacheSafe: true,
        ));

        $registry->contribute(RenderHookContributionData::extension(
            location: RenderHookLocation::HeaderAfter,
            extension: $foundationHook,
            owner: self::$packageName,
            key: 'foundation-header-navigation-foundation',
            scenario: RegisterFoundationHeaderNavigationHook::FoundationScenario,
            target: RegisterFoundationHeaderNavigationHook::Target,
            cacheSafe: true,
        ));

        return $this;
    }

    private function registerPolicies(): self
    {
        Gate::policy(Navigation::class, NavigationPolicy::class);

        return $this;
    }

    private function registerRelationships(): self
    {
        Site::resolveRelationUsing('navigations', fn (Site $site): HasMany => $site->hasMany(Navigation::class));

        return $this;
    }

    private function registerEventListeners(): self
    {
        if ($this->app->bound(self::EventListenersRegisteredFlag)) {
            return $this;
        }

        $this->app->instance(self::EventListenersRegisteredFlag, true);
        Event::listen(SiteReplicated::class, ReplicateSiteNavigationsListener::class);
        Event::listen(PageUrlChanged::class, $this->handlePageUrlChanged(...));
        Event::listen([PageSaved::class, PageDeleted::class], $this->handlePageEligibilityChanged(...));
        // By name, as not every supported Core has it: a server stopped before it could clear what a save changed.
        Event::listen('Capell\Core\Events\StoredCopiesOutdated', BuildNavigationRenderModelAction::flushPageCache(...));
        Event::listen(PageDeleted::class, $this->handlePageDeleted(...));
        Event::listen('capell.references-moved: navigations', $this->handleMenuItemsMoved(...));

        return $this;
    }

    /**
     * Publishing points menu items at a page's published copy without saving the menu, so do what a save does.
     *
     * @param  list<int>  $menuIds
     */
    private function handleMenuItemsMoved(array $menuIds): void
    {
        DB::afterCommit(static fn () => Navigation::query()->withoutGlobalScopes()->whereKey($menuIds)->get()
            ->each(resolve(NavigationObserver::class)->saved(...)));
    }

    private function registerContentGraphExtractors(): self
    {
        if (class_exists(ContentGraphRegistry::class) && ! $this->app->bound(NavigationContentGraphExtractor::class)) {
            $this->app->singleton(NavigationContentGraphExtractor::class);
            $this->app->tag(NavigationContentGraphExtractor::class, ContentGraphRegistry::TAG);
        }

        return $this;
    }

    /**
     * A menu item resolves its target page through public eligibility (publish dates, blueprint, URL status), so
     * any page save or delete can change which cached menu items are still allowed to render.
     */
    private function handlePageEligibilityChanged(PageSaved|PageDeleted $event): void
    {
        BuildNavigationRenderModelAction::flushPageCache();
    }

    /**
     * A page in the bin can be restored, so its menu items stay and are skipped while it renders as unavailable.
     * Once the page is permanently deleted its items can never resolve again, so they are removed from every menu.
     */
    private function handlePageDeleted(PageDeleted $event): void
    {
        $page = $event->page;

        if (! $page instanceof Model || $page->exists) {
            return;
        }

        $this->app->make(NavigationPageSyncer::class)->removePageFromAllNavigations($page);
    }

    private function handlePageUrlChanged(PageUrlChanged $event): void
    {
        BuildNavigationRenderModelAction::flushPageCache();
        BuildNavigationRenderModelAction::flushSharedRenderModelCache();

        CapellCore::removeCacheKey(FrontendCacheEnum::Navigations->value);
        CapellCore::removeCacheKey(FrontendCacheEnum::siteNavigations($event->site_id));

        $navigations = Navigation::query()
            ->where(function (Builder $query) use ($event): void {
                $query
                    ->where('site_id', $event->site_id)
                    ->orWhereNull('site_id');
            })
            ->where(function (Builder $query) use ($event): void {
                $query
                    ->where('language_id', $event->language_id)
                    ->orWhereNull('language_id');
            })
            ->get(['id', 'key', 'site_id', 'language_id']);

        foreach ($navigations as $navigation) {
            CapellCore::removeCacheKey(FrontendCacheEnum::navigationById((int) $navigation->getKey()));

            if ($navigation->site_id !== null) {
                CapellCore::removeCacheKey(FrontendCacheEnum::navigation(
                    $navigation->key,
                    $navigation->site_id,
                    $navigation->language_id,
                ));
            }
        }
    }

    private function registerSchemaExtender(string $tag, string $class): void
    {
        $this->app->singleton($class, fn (): object => new $class);
        $this->app->tag($class, $tag);
    }
}
