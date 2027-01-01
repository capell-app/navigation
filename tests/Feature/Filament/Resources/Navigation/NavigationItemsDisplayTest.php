<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    $this->language = Language::factory()->default()->create();
    $this->site = Site::factory()->create(['language_id' => $this->language->getKey()]);

    test()->actingAsAdmin();
});

/**
 * @return array<string, mixed>
 */
function itemsDisplayLinkItem(string $label, string $url, NavigationItemType $type = NavigationItemType::Link): array
{
    return ['label' => $label, 'type' => $type->value, 'data' => ['url' => $url], 'children' => []];
}

/**
 * @param  list<array<string, mixed>>  $items
 */
function itemsDisplayMenu(Site $site, Language $language, array $items): Navigation
{
    return Navigation::factory()->create([
        'name' => 'Footer',
        'site_id' => $site->getKey(),
        'language_id' => $language->getKey(),
        'items' => $items,
    ]);
}

it('shows the first five items as chips and counts the rest', function (int $itemCount, array $expected): void {
    $items = array_map(
        fn (int $index): array => itemsDisplayLinkItem('Item ' . $index, '/item-' . $index),
        range(1, $itemCount),
    );
    $menu = itemsDisplayMenu($this->site, $this->language, $items);

    livewire(ListNavigations::class)
        ->assertTableColumnStateSet('items', $expected, $menu);
})->with([
    'more than five' => [7, ['Item 1', 'Item 2', 'Item 3', 'Item 4', 'Item 5', '+2 more']],
    'exactly five' => [5, ['Item 1', 'Item 2', 'Item 3', 'Item 4', 'Item 5']],
    'fewer than five' => [2, ['Item 1', 'Item 2']],
]);

it('shows each editor row with its label and where it leads, including nested items', function (): void {
    $page = Page::factory()->create(['site_id' => $this->site->getKey(), 'name' => 'About us']);
    $menu = itemsDisplayMenu($this->site, $this->language, [
        [
            'label' => 'Company',
            'type' => NavigationItemType::Heading->value,
            'data' => [],
            'children' => [
                [
                    'label' => null,
                    'type' => NavigationItemType::Page->value,
                    'data' => ['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey()],
                    'children' => [],
                ],
                itemsDisplayLinkItem('Contact', '/contact'),
            ],
        ],
        itemsDisplayLinkItem('Status', 'https://status.example.com', NavigationItemType::ExternalLink),
    ]);

    livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Company')
        ->assertSee('About us')
        ->assertSee('Contact')
        ->assertSeeInOrder(['Contact', 'Link: /contact'])
        ->assertSee('https://status.example.com');
});

it('never shows a page from another site in the editor row or the list chips', function (): void {
    $otherSite = Site::factory()->create(['language_id' => $this->language->getKey()]);
    $foreignPage = Page::factory()->create(['site_id' => $otherSite->getKey(), 'name' => 'Other site secret']);
    $menu = itemsDisplayMenu($this->site, $this->language, [[
        'label' => null,
        'type' => NavigationItemType::Page->value,
        'data' => ['pageable_type' => $foreignPage->getMorphClass(), 'pageable_id' => $foreignPage->getKey()],
        'children' => [],
    ]]);

    livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Page: not found')
        ->assertDontSee('Other site secret');

    livewire(ListNavigations::class)
        ->assertTableColumnStateSet('items', [__('capell-admin::generic.unknown')], $menu)
        ->assertDontSee('Other site secret');
});

it('loads the pages behind the chips for every visible menu in one query', function (): void {
    $addMenu = function (int $index): void {
        $page = Page::factory()->create(['site_id' => $this->site->getKey(), 'name' => 'Page ' . $index]);
        itemsDisplayMenu($this->site, $this->language, [[
            'label' => null,
            'type' => NavigationItemType::Page->value,
            'data' => ['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey()],
            'children' => [],
        ]]);
    };
    $countPageQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        livewire(ListNavigations::class)->assertSee('Page 1');
        DB::disableQueryLog();

        return collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'from "pages"'))
            ->count();
    };

    $addMenu(1);
    $withOneMenu = $countPageQueries();

    foreach (range(2, 5) as $index) {
        $addMenu($index);
    }

    expect($withOneMenu)->toBe(1)
        ->and($countPageQueries())->toBe(1);
});
