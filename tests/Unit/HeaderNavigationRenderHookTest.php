<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Theme;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendContext;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Data\NavigationItemRenderData;
use Capell\Navigation\Data\NavigationRenderData;
use Capell\Navigation\Enums\HeaderNavigationBreakpoint;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Providers\NavigationServiceProvider;
use Capell\Navigation\Support\NavigationFrontendRuntimeManifestContributor;
use Capell\Navigation\Support\OptionalBladeComponent;
use Capell\Tests\Support\RenderedHtml;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\View;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\FileViewFinder;
use Livewire\Blaze\Blaze;
use Spatie\LaravelData\DataCollection;
use Symfony\Component\Process\Process;

function navigationRenderedMenu(HeaderNavigationBreakpoint $breakpoint = HeaderNavigationBreakpoint::Lg, bool $darkModeToggle = false): string
{
    Blaze::disable();
    $context = new FrontendContext(null, null, null, null, new Theme(['meta' => ['dark_mode_toggle' => $darkModeToggle]]), [], null);
    $context->setFrontendData('runtimeManifest', FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::FullLivewire));

    app()->instance(FrontendContextReader::class, $context);
    Frontend::clearResolvedInstance(FrontendContextReader::class);
    $menu = new NavigationRenderData(null, 'main', 'Main', 'menu', collect([
        new NavigationItemRenderData('Home', NavigationItemType::Link, '/home', true, collect(), ['url' => '/home']),
    ]));
    $context->setFrontendData(NavigationFrontendRuntimeManifestContributor::renderModelKey('main'), $menu);
    View::share('menu', $menu);
    View::share('navigation');

    return view('capell-navigation::components.header.navigation', [
        'menu' => $menu, 'itemClass' => '', 'breakpoint' => $breakpoint,
    ])->render();
}

it('returns the supported default and foundation responsive boundaries', function (): void {
    expect(HeaderNavigationBreakpoint::cases())->toBe([HeaderNavigationBreakpoint::Lg, HeaderNavigationBreakpoint::Xl])
        ->and(HeaderNavigationBreakpoint::Lg->mobileMediaQuery())->toBe('(max-width: 1023px)')
        ->and(HeaderNavigationBreakpoint::Xl->mobileMediaQuery())->toBe('(max-width: 1279px)');
});

it('renders both registered header scenarios with independent responsive menus', function (): void {
    navigationRenderedMenu();
    $registry = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $registry);
    new NavigationServiceProvider(app())->registerInstalledPackage();

    foreach ([
        'frontend-default-primary-navigation' => 'lg',
        'theme-foundation-primary-navigation' => 'xl',
    ] as $scenario => $breakpoint) {
        $html = $registry->renderAll(RenderHookLocation::HeaderAfter, scenario: $scenario, target: 'capell::header.index');
        $xpath = (new RenderedHtml($html));
        expect($xpath->count('//a[@href="/home"]'))->toBe(1)
            ->and($xpath->count('//button[@aria-controls="main-menu"]'))->toBe(1);
    }

    expect($registry->renderAll(RenderHookLocation::HeaderAfter, scenario: 'unrelated', target: 'capell::header.index'))->toBe('');
});

it('names the mode the light and dark switch goes to, and keeps it out of the menu that opens', function (HeaderNavigationBreakpoint $breakpoint): void {
    $html = new RenderedHtml(navigationRenderedMenu($breakpoint, darkModeToggle: true));
    $button = $html->element('//button[@*[name()="x-on:click"]="toggleDarkMode"]');

    expect($button->getAttribute('aria-label'))->toBe(__('capell-frontend::generic.dark_mode'))
        ->and(preg_replace('/\s+/', ' ', $button->getAttribute('x-bind:title')))
        ->toBe(preg_replace('/\s+/', ' ', $button->getAttribute('x-bind:aria-label')))
        ->and($html->count('//*[@id="main-menu"]//button[@*[name()="x-on:click"]="toggleDarkMode"]'))->toBe(0)
        ->and(new RenderedHtml(navigationRenderedMenu($breakpoint))->count('//button[@*[name()="x-on:click"]="toggleDarkMode"]'))->toBe(0);
})->with([
    'default header' => [HeaderNavigationBreakpoint::Lg],
    'foundation header' => [HeaderNavigationBreakpoint::Xl],
]);

it('renders a labelled menu toggle whose controlled navigation exists', function (): void {
    $html = navigationRenderedMenu();
    $xpath = (new RenderedHtml($html));
    $button = $xpath->element('//button[@aria-controls]');
    expect($button->getAttribute('aria-label'))->toBe(__('capell-frontend::generic.open_menu'))
        ->and($xpath->count('//*[@id="' . $button->getAttribute('aria-controls') . '"]'))->toBe(1);
});

it('renders the active item and its icon under the active link', function (): void {
    $item = new NavigationItemData(label: 'Home', data: ['url' => '/home', 'icon' => 'heroicon-o-home'], active: true);
    $html = view('capell-navigation::components.header.menu.item', ['item' => $item, 'itemClass' => ''])->render();
    $xpath = (new RenderedHtml($html));
    $link = $xpath->element('//a[@href="/home"]');
    expect(explode(' ', $link->getAttribute('class')))->toContain('active')
        ->and($xpath->count('//a[@href="/home"]//*[local-name()="svg"]'))->toBe(1);
});

it('renders an item whose stored icon names a non-icon component without the icon', function (): void {
    $item = new NavigationItemData(label: 'Home', data: ['url' => '/home', 'icon' => 'dynamic-component'], active: false);
    $html = view('capell-navigation::components.header.menu.item', ['item' => $item, 'itemClass' => ''])->render();
    $xpath = new RenderedHtml($html);

    expect($xpath->count('//a[@href="/home"]'))->toBe(1)
        ->and($xpath->count('//a[@href="/home"]//*[local-name()="svg"]'))->toBe(0);
});

it('only releases mobile menu inert attributes owned by navigation', function (HeaderNavigationBreakpoint $breakpoint): void {
    $nodeVersion = new Process(['node', '--version']);
    $nodeVersion->run();

    if (! $nodeVersion->isSuccessful()) {
        $this->markTestSkipped('Node.js is required to run the navigation behavior test.');
    }

    $html = (new RenderedHtml(navigationRenderedMenu($breakpoint)));
    $navigationScript = base64_encode($html->element('//script')->textContent);
    $nodeScript = <<<JS
        const assert = require('assert')
        const source = Buffer.from('{$navigationScript}', 'base64').toString('utf8')

        class Element {
            constructor(name, attributes = {}, children = []) {
                this.name = name
                this.attributes = { ...attributes }
                this.children = children
                this.disabled = false
                this.inert = Object.prototype.hasOwnProperty.call(this.attributes, 'inert')
            }

            contains(element) {
                return element === this || this.children.includes(element)
            }

            closest(selector) {
                return selector === 'header' ? header : null
            }

            querySelectorAll() {
                return this.children
            }

            setAttribute(name, value) {
                this.attributes[name] = String(value)

                if (name === 'inert') {
                    this.inert = true
                }
            }

            removeAttribute(name) {
                delete this.attributes[name]

                if (name === 'inert') {
                    this.inert = false
                }
            }

            getAttribute(name) {
                return Object.prototype.hasOwnProperty.call(this.attributes, name)
                    ? this.attributes[name]
                    : null
            }

            hasAttribute(name) {
                return Object.prototype.hasOwnProperty.call(this.attributes, name)
            }
        }

        const existingMain = new Element('main', { inert: '', 'aria-hidden': 'true' })
        const navigationOwnedMain = new Element('main')
        const navigationOwnedFooter = new Element('footer')
        const existingHeaderButton = new Element('button', { inert: '', 'aria-hidden': 'true' })
        const navigationOwnedHeaderLink = new Element('a')
        const header = new Element('header', {}, [existingHeaderButton, navigationOwnedHeaderLink])
        const root = new Element('navigation-root')

        global.window = {
            matchMedia: () => ({ matches: true, addEventListener() {}, removeEventListener() {} }),
            dispatchEvent() {},
            clearTimeout() {},
            setTimeout(callback) {
                callback()
                return 1
            },
        }
        global.document = {
            body: { classList: { add() {}, remove() {}, toggle() {} } },
            querySelectorAll: () => [existingMain, navigationOwnedMain, navigationOwnedFooter],
            addEventListener() {},
        }
        global.CustomEvent = class {
            constructor(name, options) {
                this.name = name
                this.detail = options.detail
            }
        }

        eval(source)

        const menu = window.capellHeaderNavigation()
        menu.\$el = root
        menu.mobileMenuMediaQuery = { matches: true }

        menu.setPageInert(true)

        assert.equal(existingMain.hasAttribute('data-capell-interaction-navigation-inert'), false)
        assert.equal(existingMain.hasAttribute('data-capell-interaction-navigation-aria-hidden'), false)
        assert.equal(navigationOwnedMain.getAttribute('data-capell-interaction-navigation-inert'), 'true')
        assert.equal(navigationOwnedMain.getAttribute('data-capell-interaction-navigation-aria-hidden'), 'true')
        assert.equal(navigationOwnedFooter.getAttribute('data-capell-interaction-navigation-inert'), 'true')
        assert.equal(existingHeaderButton.hasAttribute('data-capell-interaction-navigation-inert'), false)
        assert.equal(navigationOwnedHeaderLink.getAttribute('data-capell-interaction-navigation-inert'), 'true')

        menu.setPageInert(false)

        assert.equal(existingMain.hasAttribute('inert'), true)
        assert.equal(existingMain.getAttribute('aria-hidden'), 'true')
        assert.equal(navigationOwnedMain.hasAttribute('inert'), false)
        assert.equal(navigationOwnedMain.hasAttribute('aria-hidden'), false)
        assert.equal(navigationOwnedFooter.hasAttribute('inert'), false)
        assert.equal(existingHeaderButton.hasAttribute('inert'), true)
        assert.equal(existingHeaderButton.getAttribute('aria-hidden'), 'true')
        assert.equal(navigationOwnedHeaderLink.hasAttribute('inert'), false)

        // A phone is turned while the menu is open, and the header puts this link into the menu.
        menu.setPageInert(true)
        root.children.push(navigationOwnedHeaderLink)
        menu.setPageInert(false)

        assert.equal(navigationOwnedHeaderLink.hasAttribute('inert'), false)
        assert.equal(navigationOwnedHeaderLink.hasAttribute('aria-hidden'), false)
        root.children.pop()

        menu.mobileMenuMediaQuery = { matches: false }
        menu.setPageInert(true)

        assert.equal(navigationOwnedMain.hasAttribute('inert'), false)
        assert.equal(navigationOwnedHeaderLink.hasAttribute('inert'), false)
    JS;

    $process = new Process(['node']);
    $process->setInput($nodeScript);
    $process->setTimeout(10);
    $process->run();

    if (! $process->isSuccessful()) {
        throw new RuntimeException($process->getErrorOutput() . $process->getOutput());
    }

    expect($process->isSuccessful())->toBeTrue();
})->with([
    'default lg breakpoint' => HeaderNavigationBreakpoint::Lg,
    'foundation xl breakpoint' => HeaderNavigationBreakpoint::Xl,
]);

it('registers each header scenario once when a provider or registry is resolved repeatedly', function (): void {
    navigationRenderedMenu();
    foreach ([new RenderHookRegistry, new RenderHookRegistry] as $registry) {
        app()->instance(RenderHookRegistry::class, $registry);
        foreach ([new NavigationServiceProvider(app()), new NavigationServiceProvider(app())] as $provider) {
            $provider->registerInstalledPackage();
        }

        $html = $registry->renderAll(RenderHookLocation::HeaderAfter, scenario: 'frontend-default-primary-navigation', target: 'capell::header.index');
        expect(new RenderedHtml($html)->count('//a[@href="/home"]'))->toBe(1);
    }
});

it('defers rendered navigation until the package is installed', function (): void {
    navigationRenderedMenu();
    CapellCore::forcePackageInstalled(NavigationServiceProvider::$packageName, false);
    $registry = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $registry);
    $provider = new NavigationServiceProvider(app());
    $provider->register();
    $provider->boot();

    expect($registry->renderAll(RenderHookLocation::HeaderAfter, scenario: 'frontend-default-primary-navigation', target: 'capell::header.index'))->toBe('');

    CapellCore::forcePackageInstalled(NavigationServiceProvider::$packageName);
    $provider->registerInstalledPackage();
    $html = $registry->renderAll(RenderHookLocation::HeaderAfter, scenario: 'frontend-default-primary-navigation', target: 'capell::header.index');
    expect(new RenderedHtml($html)->count('//a[@href="/home"]'))->toBe(1);
});

it('renders an item with an unsafe URL as text rather than a link with an empty destination', function (): void {
    $item = new NavigationItemData(label: 'Unsafe item', data: ['url' => 'javascript:alert(1)']);
    $html = view('capell-navigation::components.header.menu.item', ['item' => $item, 'itemClass' => ''])->render();
    $xpath = (new RenderedHtml($html));

    expect($xpath->count('//a'))->toBe(0)
        ->and($xpath->count('//li//*[contains(normalize-space(.), "Unsafe item")]'))->toBeGreaterThan(0)
        ->and($html)->not->toContain('javascript:');
});

it('renders a dropdown child with an unsafe URL as text rather than a link with an empty destination', function (): void {
    Blaze::disable();
    $context = new FrontendContext(null, null, null, null, new Theme(['meta' => ['dark_mode_toggle' => false]]), [], null);
    $context->setFrontendData('runtimeManifest', FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::FullLivewire));

    app()->instance(FrontendContextReader::class, $context);
    Frontend::clearResolvedInstance(FrontendContextReader::class);

    $safe = new NavigationItemData(label: 'Safe child', data: ['url' => '/safe']);
    $unsafe = new NavigationItemData(label: 'Unsafe child', data: ['url' => 'javascript:alert(1)']);
    $parent = new NavigationItemData(label: 'Parent', data: ['url' => '/parent'], children: new DataCollection(NavigationItemData::class, [$safe, $unsafe]));
    $html = view('capell-navigation::components.header.menu.dropdown', [
        'id' => 1, 'item' => $parent, 'navigation' => null, 'index' => 0, 'itemClass' => '',
        'breakpoint' => HeaderNavigationBreakpoint::Lg, 'dropdownName' => 'parent',
    ])->render();
    $xpath = (new RenderedHtml($html));

    expect($xpath->count('//a[@href=""]'))->toBe(0)
        ->and($xpath->count('//a[@href="/safe"]'))->toBeGreaterThan(0)
        ->and($html)->not->toContain('javascript:');
});

it('makes the name of an item with pages under it a link, and opens its list with the arrow beside it', function (HeaderNavigationBreakpoint $breakpoint): void {
    navigationRenderedMenu();
    $leaf = new NavigationItemData(label: 'Rye loaf', data: ['url' => '/rye-loaf']);
    $breads = new NavigationItemData(label: 'Breads', data: ['url' => '/breads'], children: new DataCollection(NavigationItemData::class, [$leaf]));
    $bakery = new NavigationItemData(label: 'Our bakery', data: ['url' => '/our-bakery'], children: new DataCollection(NavigationItemData::class, [$breads]));
    $html = new RenderedHtml(view('capell-navigation::components.header.menu.dropdown', [
        'id' => 1, 'item' => $bakery, 'navigation' => null, 'index' => 0, 'itemClass' => '', 'breakpoint' => $breakpoint,
    ])->render());

    // An expression whose quotes were escaped twice would stop the menu from opening.
    foreach (['x-effect', 'x-on:keydown.escape', 'x-on:focusin.window'] as $expression) {
        expect($html->element('//li[@*[name()="' . $expression . '"]]')->getAttribute($expression))
            ->not->toBe('')->not->toContain('&#039;')->not->toContain('&amp;');
    }

    foreach (['/our-bakery' => 'Our bakery', '/breads' => 'Breads'] as $address => $name) {
        $button = $html->element('//a[@href="' . $address . '"]/following-sibling::button[1]');

        expect(trim($html->element('//a[@href="' . $address . '"]')->textContent))->toBe($name)
            ->and($button->getAttribute('aria-label'))->toBe('More under ' . $name)
            ->and(trim($button->textContent))->toBe('')
            ->and($button->hasAttribute(':aria-expanded'))->toBeTrue();
    }

    // The list inside opens in place, so the panel around it cannot cut it off.
    expect($html->count('//li[contains(@class, "capell-menu-parent-inside")]/a[@href="/breads"]'))->toBe(1)
        ->and($html->count('//li[contains(@class, "capell-menu-parent-inside")]/a[@href="/our-bakery"]'))->toBe(0);
})->with([
    'default header' => [HeaderNavigationBreakpoint::Lg],
    'foundation header' => [HeaderNavigationBreakpoint::Xl],
]);

it('keeps the name on the button when an item with pages under it has no page of its own', function (?string $url): void {
    navigationRenderedMenu();
    $child = new NavigationItemData(label: 'Prices', data: ['url' => '/prices']);
    $heading = new NavigationItemData(label: 'Services', data: ['url' => $url], children: new DataCollection(NavigationItemData::class, [$child]));
    $html = new RenderedHtml(view('capell-navigation::components.header.menu.dropdown', [
        'id' => 1, 'item' => $heading, 'navigation' => null, 'index' => 0, 'itemClass' => '', 'breakpoint' => HeaderNavigationBreakpoint::Xl,
    ])->render());
    $button = $html->element('//button[@*[name()="x-ref"]]');

    expect(trim($button->textContent))->toBe('Services')
        ->and($button->hasAttribute('aria-label'))->toBeFalse()
        ->and($html->count('//a'))->toBe(1);
})->with(['a heading' => [null], 'no address in this language' => ['#'], 'an unsafe address' => ['javascript:alert(1)']]);

it('renders menu children as a plain nested list when no theme provides the dropdown', function (): void {
    // The monorepo test application registers Theme Foundation, so remove its views and give the guard a Blade compiler without it.
    $finder = View::getFinder();
    assert($finder instanceof FileViewFinder);
    View::replaceNamespace('capell', array_values(array_filter(
        $finder->getHints()['capell'],
        static fn (string $path): bool => ! str_contains($path, '/theme-foundation/'),
    )));
    app()->instance(OptionalBladeComponent::class, new OptionalBladeComponent(new BladeCompiler(resolve(Filesystem::class), sys_get_temp_dir())));
    expect(resolve(OptionalBladeComponent::class)->resolves('capell::dropdown'))->toBeFalse()
        ->and(resolve(BladeCompiler::class)->getAnonymousComponentPaths())->not->toBeEmpty();

    Blaze::disable();
    $context = new FrontendContext(null, null, null, null, new Theme(['meta' => ['dark_mode_toggle' => false]]), [], null);
    $manifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::FullLivewire);
    $manifest->usesAlpine = true;

    $context->setFrontendData('runtimeManifest', $manifest);
    app()->instance(FrontendContextReader::class, $context);
    Frontend::clearResolvedInstance(FrontendContextReader::class);
    $menu = new NavigationRenderData(null, 'main', 'Main', 'menu', collect([
        new NavigationItemRenderData('Products', NavigationItemType::Link, '/products', false, collect([
            new NavigationItemRenderData('Widgets', NavigationItemType::Link, '/products/widgets', false, collect(), ['url' => '/products/widgets']),
        ]), ['url' => '/products']),
    ]));
    $context->setFrontendData(NavigationFrontendRuntimeManifestContributor::renderModelKey('main'), $menu);
    View::share('menu', $menu);
    View::share('navigation');

    $html = view('capell-navigation::components.header.navigation', [
        'menu' => $menu, 'itemClass' => '', 'breakpoint' => HeaderNavigationBreakpoint::Lg,
    ])->render();
    $xpath = new RenderedHtml($html);

    expect($xpath->count('//li[a[@href="/products"]]/ul//a[@href="/products/widgets"]'))->toBe(1)
        ->and($html)->not->toContain('_toggle');
});

it('keeps apostrophes in the header toggle labels from breaking the Alpine expressions', function (): void {
    resolve('translator')->addLines([
        'generic.open_menu' => "Ouvrir l'menu",
        'generic.close_menu' => "Fermer l'menu",
    ], app()->getLocale(), 'capell-frontend');

    $html = navigationRenderedMenu();

    expect($html)
        ->toContain('Ouvrir l\\u0027menu')
        ->not->toContain("'Fermer l&#039;menu'")
        ->not->toContain("'Ouvrir l&#039;menu'");
});
