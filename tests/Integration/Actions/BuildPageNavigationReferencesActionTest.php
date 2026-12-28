<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\BuildPageNavigationReferencesAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

it('returns only same-site navigations that reference the page morph', function (): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    $matchingNavigation = Navigation::factory()
        ->site($site)
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ],
        ])
        ->create(['name' => 'Matching']);

    Navigation::factory()
        ->site($otherSite)
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ],
        ])
        ->create(['name' => 'Other site']);

    Navigation::factory()
        ->site($site)
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => 'other-morph',
                ],
                'children' => [],
            ],
        ])
        ->create(['name' => 'Other morph']);

    $references = BuildPageNavigationReferencesAction::run($page);

    expect($references)->toHaveCount(1)
        ->and($references->first()?->is($matchingNavigation))->toBeTrue();
});

it('finds nested page navigation references', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    $navigation = Navigation::factory()
        ->site($site)
        ->items([
            [
                'type' => NavigationItemType::Link->value,
                'data' => ['url' => '/parent'],
                'children' => [
                    [
                        'type' => NavigationItemType::Page->value,
                        'data' => [
                            'pageable_id' => $page->getKey(),
                            'pageable_type' => $page->getMorphClass(),
                        ],
                        'children' => [],
                    ],
                ],
            ],
        ])
        ->create();

    $references = BuildPageNavigationReferencesAction::run($page);

    expect($references)->toHaveCount(1)
        ->and($references->first()?->is($navigation))->toBeTrue();
});

it('includes global navigations that reference the page morph', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    $navigation = Navigation::factory()
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ],
        ])
        ->create([
            'name' => 'Global',
            'site_id' => null,
        ]);

    $references = BuildPageNavigationReferencesAction::run($page);

    expect($references)->toHaveCount(1)
        ->and($references->first()?->is($navigation))->toBeTrue();
});

it('uses the indexed page references table instead of scanning navigation item json', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    $navigation = Navigation::factory()
        ->site($site)
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ],
        ])
        ->create();

    expect(DB::table('navigation_page_references')
        ->where('navigation_id', $navigation->getKey())
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->exists())->toBeTrue();

    DB::enableQueryLog();

    $references = BuildPageNavigationReferencesAction::run($page);

    expect($references)->toHaveCount(1)
        ->and($references->first()?->is($navigation))->toBeTrue()
        ->and(navigationReferenceQueriesUsingItemsLike())->toBe([])
        ->and(navigationReferenceStandalonePivotQueries())->toBe([])
        ->and(navigationReferenceExistsQueries())->not->toBeEmpty();
});

it('memoizes page navigation references for repeated form renders in one request', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    Navigation::factory()
        ->site($site)
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ],
        ])
        ->create();

    app()->instance('request', Request::create('/admin/pages/' . $page->getKey() . '/edit'));
    DB::enableQueryLog();

    $firstReferences = BuildPageNavigationReferencesAction::run($page);
    $navigationQueryCountAfterFirstRun = navigationReferenceLookupQueryCount();
    expect(request()->attributes->has('capell.navigation.page_references'))->toBeTrue();
    $secondReferences = BuildPageNavigationReferencesAction::run($page);

    expect($firstReferences)->toHaveCount(1)
        ->and($secondReferences)->toHaveCount(1)
        ->and(navigationReferenceLookupQueries())->toHaveCount($navigationQueryCountAfterFirstRun);
});

it('refreshes indexed references when navigation items change', function (): void {
    $site = Site::factory()->create();
    $firstPage = Page::factory()->site($site)->create();
    $secondPage = Page::factory()->site($site)->create();

    $navigation = Navigation::factory()
        ->site($site)
        ->items([
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $firstPage->getKey(),
                    'pageable_type' => $firstPage->getMorphClass(),
                ],
                'children' => [],
            ],
        ])
        ->create();

    expect(BuildPageNavigationReferencesAction::run($firstPage))->toHaveCount(1);

    $navigation->update([
        'items' => [
            [
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'pageable_id' => $secondPage->getKey(),
                    'pageable_type' => $secondPage->getMorphClass(),
                ],
                'children' => [],
            ],
        ],
    ]);

    expect(BuildPageNavigationReferencesAction::run($firstPage))->toHaveCount(0)
        ->and(BuildPageNavigationReferencesAction::run($secondPage))->toHaveCount(1)
        ->and(DB::table('navigation_page_references')->where('navigation_id', $navigation->getKey())->count())->toBe(1);
});

it('ignores stale indexed references that are not present in navigation item data', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    $navigation = Navigation::factory()
        ->site($site)
        ->items([])
        ->create();

    DB::table('navigation_page_references')->insert([
        'navigation_id' => $navigation->getKey(),
        'site_id' => $site->getKey(),
        'language_id' => null,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::enableQueryLog();

    $references = BuildPageNavigationReferencesAction::run($page);

    expect($references)->toHaveCount(0)
        ->and(navigationReferenceQueriesUsingItemsLike())->toBe([])
        ->and(navigationReferenceStandalonePivotQueries())->toBe([]);
});

/**
 * @return list<string>
 */
function navigationReferenceQueriesUsingItemsLike(): array
{
    $itemsColumn = DB::connection()->getQueryGrammar()->wrap('items');

    return array_values(collect(DB::getQueryLog())
        ->map(static fn (array $query): string => (string) ($query['query'] ?? ''))
        ->filter(static fn (string $query): bool => str_contains($query, $itemsColumn . ' like'))
        ->values()
        ->all());
}

/**
 * @return list<string>
 */
function navigationReferenceStandalonePivotQueries(): array
{
    $referencesTable = DB::connection()->getQueryGrammar()->wrapTable('navigation_page_references');
    $navigationsTable = DB::connection()->getQueryGrammar()->wrapTable('navigations');

    return array_values(collect(DB::getQueryLog())
        ->map(static fn (array $query): string => (string) ($query['query'] ?? ''))
        ->filter(static fn (string $query): bool => str_contains($query, 'from ' . $referencesTable)
            && ! str_contains($query, 'from ' . $navigationsTable))
        ->values()
        ->all());
}

/**
 * @return list<string>
 */
function navigationReferenceExistsQueries(): array
{
    return array_values(collect(DB::getQueryLog())
        ->map(static fn (array $query): string => strtolower((string) ($query['query'] ?? '')))
        ->filter(static fn (string $query): bool => str_contains($query, 'exists')
            && str_contains($query, 'navigation_page_references'))
        ->values()
        ->all());
}

function navigationReferenceLookupQueryCount(): int
{
    return count(navigationReferenceLookupQueries());
}

/**
 * @return list<string>
 */
function navigationReferenceLookupQueries(): array
{
    $referencesTable = DB::connection()->getQueryGrammar()->wrapTable('navigation_page_references');
    $navigationsTable = DB::connection()->getQueryGrammar()->wrapTable('navigations');

    return array_values(collect(DB::getQueryLog())
        ->map(static fn (array $query): string => (string) ($query['query'] ?? ''))
        ->filter(static fn (string $query): bool => str_contains($query, $referencesTable) || str_contains($query, 'from ' . $navigationsTable))
        ->values()
        ->all());
}

it('tells the delete box how many different menus link to the pages', function (): void {
    $site = Site::factory()->create();
    $pages = Page::factory()->site($site)->count(3)->create();
    $link = static fn (Page $page): array => [
        'type' => NavigationItemType::Page->value,
        'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()],
        'children' => [],
    ];
    Navigation::factory()->site($site)->items([$link($pages[0]), $link($pages[1])])->create(['name' => 'Both']);
    Navigation::factory()->site($site)->items([$link($pages[1])])->create(['name' => 'Second only']);

    $menusLinkingTo = resolve('capell.admin.menus-linking-to-pages');

    expect($menusLinkingTo([$pages[0], $pages[1]]))->toBe(2)
        ->and($menusLinkingTo([$pages[0]]))->toBe(1)
        ->and($menusLinkingTo([$pages[2]]))->toBe(0);
});

it('counts a menu kept in two languages once for the delete box, as the page editor does', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();

    foreach (Language::factory()->count(2)->create() as $language) {
        Navigation::factory()->site($site)->language($language)->items([[
            'type' => NavigationItemType::Page->value,
            'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()],
            'children' => [],
        ]])->create(['key' => 'main']);
    }

    $menusLinkingTo = resolve('capell.admin.menus-linking-to-pages');

    expect(BuildPageNavigationReferencesAction::run($page))->toHaveCount(2)
        ->and($menusLinkingTo([$page]))->toBe(1);
});
