<?php

declare(strict_types=1);

use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Themes\ThemeChromeRegistry;
use Capell\Navigation\Enums\NavigationHandle;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\View\DynamicComponent;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;

uses(TestingFrontend::class);

function navigationFeaturePageUrl(Page $page): string
{
    $pageUrl = $page->pageUrl;

    throw_if($pageUrl === null, RuntimeException::class, 'Expected page URL for navigation feature assertion.');

    return $pageUrl->full_url;
}

beforeEach(function (): void {
    registerThemedHeaderComponentForRendering();
});

test('frontend default theme displays the main navigation menu', function (): void {
    $theme = Theme::factory()
        ->defaultMeta()
        ->state([
            'key' => 'frontend-fallback-default',
            'meta' => [
                ...Theme::factory()->defaultMeta()->make()->meta,
                'footer' => false,
                'header_file' => 'capell::header.index',
            ],
        ])
        ->create();

    [$page] = createFrontendPageWithMainNavigation($theme);

    $response = get(navigationFeaturePageUrl($page));

    $response
        ->assertOk()
        ->assertSee('Docs')
        ->assertSee('window.capellHeaderNavigation', false);

    $response
        ->assertElementExists('#main-menu[aria-label="' . __('capell-navigation::public.landmark.main') . '"]')
        ->assertElementExists('[aria-controls="main-menu"]')
        ->assertElementExists(fn (AssertElement $body): BaseAssert => $body->doesntContain('#header'));
});

test('themed header displays the main navigation menu', function (): void {
    $theme = Theme::factory()
        ->defaultMeta()
        ->state([
            'key' => 'foundation-rendering-test',
            'meta' => [
                ...Theme::factory()->defaultMeta()->make()->meta,
                'footer' => false,
                'header_file' => 'capell-navigation-test::header',
            ],
        ])
        ->create();

    [$page] = createFrontendPageWithMainNavigation($theme);

    $response = get(navigationFeaturePageUrl($page));

    $response
        ->assertOk()
        ->assertSee('Docs')
        ->assertSee('window.capellHeaderNavigation', false);

    $response
        ->assertElementExists('#main-menu[aria-label="' . __('capell-navigation::public.landmark.main') . '"]')
        ->assertElementExists('[aria-controls="main-menu"]')
        ->assertElementExists('#header');
});

test('a page still opens when its site has a menu in this place', function (NavigationHandle $handle): void {
    $site = Site::factory()->withTranslations()->create();

    $home = Page::factory()->site($site)->home()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();

    $language = $site->languages->first();

    Navigation::factory()
        ->site($site)
        ->language($language)
        ->state([
            'key' => $handle,
            'items' => [
                [
                    'type' => NavigationItemType::Page,
                    'data' => [
                        'pageable_id' => $home->id,
                        'pageable_type' => $home->getMorphClass(),
                    ],
                ],
                [
                    'type' => NavigationItemType::Page,
                    'data' => [
                        'pageable_id' => $page->id,
                        'pageable_type' => $page->getMorphClass(),
                    ],
                ],
            ],
        ])
        ->create();

    get(navigationFeaturePageUrl($page))->assertOk();
})->with([
    'main' => NavigationHandle::Main,
    'footer' => NavigationHandle::Footer,
    'sub-footer' => NavigationHandle::SubFooter,
]);

test('anonymous frontend menu output leaks no admin internals', function (): void {
    $theme = Theme::factory()
        ->defaultMeta()
        ->state([
            'key' => 'foundation-public-safety-test',
            'meta' => [
                ...Theme::factory()->defaultMeta()->make()->meta,
                'footer' => false,
                'header_file' => 'capell-navigation-test::header',
            ],
        ])
        ->create();

    [$page, $site] = createFrontendPageWithMainNavigation($theme);

    expect(auth()->check())->toBeFalse();

    $response = get(navigationFeaturePageUrl($page))->assertOk();

    assertNavigationPublicOutputContainsNoAdminInternals($response, $page);
});

test('non-admin frontend menu output leaks no admin internals', function (): void {
    $theme = Theme::factory()
        ->defaultMeta()
        ->state([
            'key' => 'foundation-public-safety-non-admin-test',
            'meta' => [
                ...Theme::factory()->defaultMeta()->make()->meta,
                'footer' => false,
                'header_file' => 'capell-navigation-test::header',
            ],
        ])
        ->create();

    [$page] = createFrontendPageWithMainNavigation($theme);

    actingAs(UserFactory::new()->createOne());

    expect(auth()->check())->toBeTrue();

    $response = get(navigationFeaturePageUrl($page))->assertOk();

    assertNavigationPublicOutputContainsNoAdminInternals($response, $page);
});

/**
 * @return array{0: Page, 1: Site}
 */
function createFrontendPageWithMainNavigation(Theme $theme): array
{
    $site = Site::factory()
        ->theme($theme)
        ->withTranslations()
        ->create();

    $home = Page::factory()->site($site)->home()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();

    $language = $site->languages->first();

    Navigation::factory()
        ->site($site)
        ->language($language)
        ->state([
            'key' => NavigationHandle::Main,
            'items' => [
                [
                    'label' => 'Docs',
                    'type' => NavigationItemType::Page,
                    'data' => [
                        'pageable_id' => $home->id,
                        'pageable_type' => $home->getMorphClass(),
                    ],
                ],
                [
                    'label' => 'Current',
                    'type' => NavigationItemType::Page,
                    'data' => [
                        'pageable_id' => $page->id,
                        'pageable_type' => $page->getMorphClass(),
                    ],
                ],
            ],
        ])
        ->create();

    return [$page, $site];
}

function registerThemedHeaderComponentForRendering(): void
{
    Blade::componentNamespace('Capell\\Navigation\\Tests\\Fixtures\\View\\Components', 'capell-navigation-test');
    View::addNamespace('capell-navigation-test', __DIR__ . '/../../../Fixtures/views');

    // Stored theme selectors must be registered; the theme packages that own these are not loaded here.
    $chrome = resolve(ThemeChromeRegistry::class);
    $chrome->registerHeader('capell::header.index', 'Default header');
    $chrome->registerHeader('capell-navigation-test::header', 'Navigation test header');

    clearDynamicComponentResolverCache();
}

function clearDynamicComponentResolverCache(): void
{
    $dynamicComponent = new ReflectionClass(DynamicComponent::class);

    $compiler = $dynamicComponent->getProperty('compiler');
    $compiler->setValue(null);

    $componentClasses = $dynamicComponent->getProperty('componentClasses');
    $componentClasses->setValue([]);
}

/**
 * @template TResponse of \Symfony\Component\HttpFoundation\Response
 *
 * @param  TestResponse<TResponse>  $response
 */
function assertNavigationPublicOutputContainsNoAdminInternals(TestResponse $response, Page $page): void
{
    $response
        ->assertSee('Docs')
        ->assertDontSee('pageable_id', false)
        ->assertDontSee('pageable_type', false)
        ->assertDontSee('is_visible', false)
        ->assertDontSee(Page::class, false)
        ->assertDontSee('"id":' . $page->id, false)
        ->assertDontSee('/admin/', false)
        ->assertDontSee('NavigationResource', false);
}

test('a menu item can list the pages below its page', function (): void {
    $theme = Theme::factory()
        ->defaultMeta()
        ->state([
            'key' => 'foundation-children-test',
            'meta' => [
                ...Theme::factory()->defaultMeta()->make()->meta,
                'footer' => false,
                'header_file' => 'capell-navigation-test::header',
            ],
        ])
        ->create();

    [$page, $site] = createFrontendPageWithMainNavigation($theme);
    $language = $site->languages->first();
    Page::factory()->site($site)->withTranslations($language, ['title' => 'Opening hours'])->parent($page)->create();
    Page::factory()->site($site)->withTranslations($language, ['title' => 'Parking'])->parent($page)->create();

    Navigation::query()->where('key', NavigationHandle::Main)->sole()->update(['items' => [[
        'label' => 'Current',
        'type' => NavigationItemType::Page,
        'data' => [
            'pageable_id' => $page->id,
            'pageable_type' => $page->getMorphClass(),
            'auto_children' => true,
        ],
    ]]]);

    get(navigationFeaturePageUrl($page))->assertOk()->assertSee('Opening hours')->assertSee('Parking');
});
