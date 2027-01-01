<?php

declare(strict_types=1);

use Capell\Core\Data\PageVariationData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Navigation\Actions\CheckSavedNavigationItemsAction;
use Capell\Navigation\Actions\IsUnusedMenuCopyAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Components\Forms\Navigation\PageItemTypes;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\SafeUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    $this->english = Language::factory()->default()->create(['name' => 'English', 'code' => 'en', 'locale' => 'en_GB']);
    $this->german = Language::factory()->create(['name' => 'Deutsch', 'code' => 'de', 'locale' => 'de_DE']);
    $this->site = Site::factory()->language($this->english)->withTranslations(siteDomainData: [
        'scheme' => 'https', 'domain' => 'bakery.example.test', 'path' => null,
    ])->create();
    SiteDomain::factory()->create([
        'site_id' => $this->site->getKey(), 'language_id' => $this->german->getKey(),
        'scheme' => 'https', 'domain' => 'bakery.example.test', 'path' => '/de',
    ]);
    $this->site->unsetRelations();

    test()->actingAsAdmin();
});

/** @param array<string, Language> $addresses */
function editorPage(Site $site, string $name, array $addresses): Page
{
    $page = Page::factory()->site($site)->create(['name' => $name]);

    foreach ($addresses as $address => $language) {
        $words = Translation::factory()->state(['title' => $name . ' ' . $language->code, 'language_id' => $language->getKey()])->slug($address)->make();
        $page->translations()->create($words->only($words->getFillable()));
        $page->pageUrls()->where('language_id', $language->getKey())->update(['url' => $address]);
    }

    return $page;
}

/** @param list<Page> $pages */
function editorMenu(Site $site, ?Language $language, array $pages, string $key = 'main'): Navigation
{
    return Navigation::factory()->site($site)->create([
        'key' => $key, 'language_id' => $language?->getKey(),
        'items' => array_map(static fn (Page $page): array => [
            'label' => null, 'type' => NavigationItemType::Page->value,
            'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), 'site_id' => $site->getKey()],
        ], $pages),
    ]);
}

/** @return list<string> name and small line of every row */
function editorRows(Navigation $menu): array
{
    $html = livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])->assertSuccessful()->html();
    $rows = [];

    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('.capell-menu-name') as $row) {
        $rows[] = trim((string) $row->querySelector('.capell-menu-label')?->textContent) . ' | ' . trim((string) $row->querySelector('.capell-menu-address')?->textContent);
    }

    return $rows;
}

it('shows the address a page has in the language of the menu', function (): void {
    $hours = editorPage($this->site, 'Hours', ['/when-we-are-open' => $this->english, '/oeffnungszeiten' => $this->german]);

    expect(editorRows(editorMenu($this->site, $this->german, [$hours])))->toBe(['Hours | Page: /de/oeffnungszeiten'])
        ->and(editorRows(editorMenu($this->site, $this->english, [$hours])))->toBe(['Hours | Page: /when-we-are-open']);
});

it('keeps the name of a page that visitors do not get, and says why', function (): void {
    $binned = editorPage($this->site, 'Old offers', ['/old-offers' => $this->german]);
    $draft = editorPage($this->site, 'New offers', ['/new-offers' => $this->german]);
    $english = editorPage($this->site, 'Jobs', ['/jobs' => $this->english]);
    $binned->delete();
    $draft->update(['visible_from' => now()->addDay()]);
    $menu = editorMenu($this->site, $this->german, [$binned, $draft, $english]);

    expect(editorRows($menu))->toBe([
        'Old offers | In the bin',
        'New offers | Not live',
        "Jobs | Not in this menu's language",
    ])->and(CheckSavedNavigationItemsAction::run($menu)[2]->status)->toBe('not_in_language');
});

it('finds articles when somebody searches for a page, and makes the item an article', function (): void {
    CapellCore::registerPageVariation(new PageVariationData(name: 'article', model: Page::class));
    $page = editorPage($this->site, 'Sourdough story', ['/sourdough-story' => $this->english]);
    $menu = editorMenu($this->site, $this->english, []);
    $found = (new PageItemTypes($this->site->getKey(), $this->english->getKey()))->search('page', 50, 'Sourdough');

    expect($found)->toBe([
        $page->id => 'Sourdough story · /sourdough-story',
        'article:' . $page->id => 'Sourdough story · /sourdough-story · Article',
    ]);

    livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])
        ->mountAction(TestAction::make('add')->schemaComponent('items', schema: 'form'))
        ->set('mountedActions.0.data.data.pageable_id', 'article:' . $page->id)
        ->assertSet('mountedActions.0.data.data.pageable_id', $page->id)
        ->assertSet('mountedActions.0.data.data.pageable_type', 'article');
});

it('calls the kinds of page by their German names in a German panel', function (): void {
    app()->setLocale('de');

    expect(PageItemTypes::kinds()['page'])->toBe('Seite');
});

it('uses one German word for an item inside another', function (): void {
    $words = require dirname(__DIR__, 3) . '/resources/lang/de/generic.php';

    expect(json_encode($words, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('Unterpunkt')->toContain('Untereintrag');
});

it('puts https:// before a website typed without it', function (): void {
    $menu = editorMenu($this->site, $this->english, []);

    livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])
        ->mountAction(TestAction::make('add')->schemaComponent('items', schema: 'form'))
        ->fillForm(['type' => NavigationItemType::Link->value, 'label' => 'Instagram'])
        ->fillForm(['data.url' => 'www.instagram.com/bakery'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(data_get(collect($menu->refresh()->items)->first(), 'data.url'))->toBe('https://www.instagram.com/bakery');
});

it('leaves every other address as it was typed', function (string $typed, string $kept): void {
    expect(SafeUrl::complete($typed))->toBe($kept);
})->with([
    'a path' => ['/contact', '/contact'],
    'an anchor' => ['#hours', '#hours'],
    'a full address' => ['http://example.com/a', 'http://example.com/a'],
    'a script' => ['javascript:alert(1)', 'javascript:alert(1)'],
    'a file' => ['prices.pdf', 'prices.pdf'],
    'one word' => ['contact', 'contact'],
    'an e-mail address' => ['hello@example.com', 'hello@example.com'],
    'spaces around' => [' example.com ', 'https://example.com'],
]);

it('says that a copied menu is shown nowhere until a place uses it', function (): void {
    $copy = editorMenu($this->site, $this->english, [], 'main-2');
    $main = editorMenu($this->site, $this->english, []);
    $chosen = editorMenu($this->site, $this->english, [], 'christmas');
    $unused = __('capell-navigation::generic.impact_preview_unused');

    livewire(EditNavigation::class, ['record' => $copy->getRouteKey()])->assertSee($unused);
    livewire(EditNavigation::class, ['record' => $main->getRouteKey()])->assertDontSee($unused);
    // A theme of one's own may ask for a key that somebody chose, so nothing is claimed about it.
    livewire(EditNavigation::class, ['record' => $chosen->getRouteKey()])->assertDontSee($unused);

    // Layout Builder's table is not part of this package's tests.
    Relation::morphMap(['widget' => Widget::class]);
    Schema::create((new Widget)->getTable(), function (Blueprint $table): void {
        $table->id();
        $table->json('meta')->nullable();
        $table->softDeletes();
    });

    expect(IsUnusedMenuCopyAction::run($copy))->toBeTrue();

    DB::table((new Widget)->getTable())->insert(['meta' => json_encode(['navigation' => 'main-2'], JSON_THROW_ON_ERROR)]);

    expect(IsUnusedMenuCopyAction::run($copy))->toBeFalse();
});
