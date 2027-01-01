<?php

declare(strict_types=1);

use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Loader\NavigationItemsLoader;
use Illuminate\Support\Collection;

beforeEach(function (): void {
    NavigationItemsLoader::flushPageCache();

    $this->english = Language::factory()->default()->create(['name' => 'English', 'code' => 'en', 'locale' => 'en_GB']);
    $this->german = Language::factory()->create(['name' => 'Deutsch', 'code' => 'de', 'locale' => 'de_DE']);
    $this->site = Site::factory()->language($this->english)->withTranslations(siteDomainData: [
        'scheme' => 'https', 'domain' => 'bakery.example.test', 'path' => null,
    ])->create();
    $this->germanDomain = SiteDomain::factory()->create([
        'site_id' => $this->site->getKey(), 'language_id' => $this->german->getKey(),
        'scheme' => 'https', 'domain' => 'bakery.example.test', 'path' => '/de',
    ]);

    $this->site->unsetRelations();

    // The visitor stands on a page that is not in the menu, so nothing comes from the page itself.
    $this->current = menuLanguagePage($this->site, 'Imprint', [[$this->english, 'Imprint', '/imprint'], [$this->german, 'Impressum', '/impressum']]);
});

/** @param list<array{Language, string, string}> $texts */
function menuLanguagePage(Site $site, string $name, array $texts, ?Page $parent = null): Page
{
    $factory = Page::factory()->site($site);

    if ($parent instanceof Page) {
        $factory = $factory->parent($parent);
    }

    $page = $factory->create(['name' => $name]);
    assert($page instanceof Page);

    foreach ($texts as [$language, $title, $address]) {
        $words = Translation::factory()->state(['title' => $title, 'language_id' => $language->getKey()])->slug($address)->make();
        $page->translations()->create($words->only($words->getFillable()));
        $page->pageUrls()->where('language_id', $language->getKey())->whereNull('type')->update(['url' => $address]);
    }

    return $page;
}

/**
 * @param  list<Page>  $pages
 * @param  array<string, mixed>  $data
 * @return array<array-key, array{string|null, mixed}> name and address of every item, then of the items under it
 */
function menuInLanguage(Site $site, Language $language, SiteDomain $domain, Page $current, array $pages, array $data = []): array
{
    $menu = Navigation::factory()->site($site)->create([
        'key' => 'main-' . $language->code . '-' . count($pages), 'language_id' => null,
        'items' => array_map(static fn (Page $page): array => [
            'label' => null, 'type' => NavigationItemType::Page->value,
            'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), ...$data],
        ], $pages),
    ]);
    $flat = static function (iterable $items) use (&$flat): array {
        $rows = [];

        foreach ($items as $item) {
            assert($item instanceof NavigationItemData);
            $rows = [...$rows, [$item->label, $item->data['url'] ?? null], ...$flat($item->children?->all() ?? [])];
        }

        return $rows;
    };

    /** @var Collection<int, NavigationItemData> $items */
    $items = new NavigationItemsLoader($menu, $current->fresh() ?? $current, $site, $language, $domain)->load();

    return $flat($items);
}

it('shows each language its own names and addresses', function (): void {
    $bakery = menuLanguagePage($this->site, 'Our bakery', [[$this->english, 'Our bakery', '/our-bakery'], [$this->german, 'Unsere Bäckerei', '/unsere-baeckerei']]);
    // Written in German first, so that the order of the rows cannot decide.
    $hours = menuLanguagePage($this->site, 'When we are open', [[$this->german, 'Öffnungszeiten', '/oeffnungszeiten'], [$this->english, 'When we are open', '/when-we-are-open']]);
    $englishDomain = SiteDomain::query()->where('language_id', $this->english->getKey())->firstOrFail();

    expect(menuInLanguage($this->site, $this->german, $this->germanDomain, $this->current, [$bakery, $hours]))->toBe([
        ['Unsere Bäckerei', 'https://bakery.example.test/de/unsere-baeckerei'],
        ['Öffnungszeiten', 'https://bakery.example.test/de/oeffnungszeiten'],
    ])->and(menuInLanguage($this->site, $this->english, $englishDomain, $this->current, [$bakery, $hours]))->toBe([
        ['Our bakery', 'https://bakery.example.test/our-bakery'],
        ['When we are open', 'https://bakery.example.test/when-we-are-open'],
    ]);
});

it('leaves out a page the language does not have, as every list of pages does', function (): void {
    $jobs = menuLanguagePage($this->site, 'Jobs', [[$this->english, 'Jobs', '/jobs']]);

    expect(menuInLanguage($this->site, $this->german, $this->germanDomain, $this->current, [$jobs]))->toBe([]);
});

it('shows a page in the language that the owner chose to fall back to', function (): void {
    $this->german->update(['fallback_language_id' => $this->english->getKey()]);
    $jobs = menuLanguagePage($this->site, 'Jobs', [[$this->english, 'Jobs', '/jobs']]);

    expect(menuInLanguage($this->site, $this->german->refresh(), $this->germanDomain, $this->current, [$jobs]))
        ->toBe([['Jobs', 'https://bakery.example.test/jobs']]);
});

it('adds only the pages of the language below an item that lists its sub-pages', function (): void {
    $breads = menuLanguagePage($this->site, 'Breads', [[$this->english, 'Breads', '/breads'], [$this->german, 'Brote', '/brote']]);
    menuLanguagePage($this->site, 'Rye loaf', [[$this->english, 'Rye loaf', '/breads/rye'], [$this->german, 'Roggenbrot', '/brote/roggen']], $breads);
    menuLanguagePage($this->site, 'Crumpets', [[$this->english, 'Crumpets', '/breads/crumpets']], $breads);

    expect(menuInLanguage($this->site, $this->german, $this->germanDomain, $this->current, [$breads], ['auto_children' => true]))->toBe([
        ['Brote', 'https://bakery.example.test/de/brote'],
        ['Roggenbrot', 'https://bakery.example.test/de/brote/roggen'],
    ]);
});

it('links to the page itself, never to an old address that forwards to it', function (): void {
    $bakery = Page::factory()->site($this->site)->create(['name' => 'Our bakery']);
    $bakery->translations()->create(['language_id' => $this->german->getKey(), 'title' => 'Unsere Bäckerei']);
    PageUrl::query()->where('pageable_id', $bakery->getKey())->where('pageable_type', $bakery->getMorphClass())->forceDelete();

    foreach ([['/alt', UrlTypeEnum::Redirect], ['/unsere-baeckerei', null]] as [$address, $type]) {
        PageUrl::query()->create([
            'pageable_type' => $bakery->getMorphClass(), 'pageable_id' => $bakery->getKey(), 'site_id' => $this->site->getKey(),
            'language_id' => $this->german->getKey(), 'url' => $address, 'type' => $type, 'status' => true,
        ]);
    }

    expect(menuInLanguage($this->site, $this->german, $this->germanDomain, $this->current, [$bakery]))
        ->toBe([['Unsere Bäckerei', 'https://bakery.example.test/de/unsere-baeckerei']]);
});

it('leaves a page without a title in this language out of the menu, and never shows its name', function (): void {
    $shop = menuLanguagePage($this->site, 'Shop, internal name', [[$this->german, 'Laden', '/laden']]);
    $english = menuLanguagePage($this->site, 'Jobs, internal name', [[$this->english, 'Jobs', '/jobs']]);

    $menu = menuInLanguage($this->site, $this->german, $this->germanDomain, $this->current, [$shop, $english]);

    expect($menu)->toHaveCount(1)->and($menu[0][0])->toBe('Laden');
});
