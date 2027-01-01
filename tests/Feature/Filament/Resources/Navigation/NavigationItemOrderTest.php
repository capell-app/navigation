<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Actions\BuildNavigationRenderModelAction;
use Capell\Navigation\Actions\ReorderNavigationItemsAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\MySqlKeyOrder;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

use Spatie\LaravelData\DataCollection;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->language = Language::factory()->default()->create();
    $this->site = Site::factory()->language($this->language)->withTranslations(siteDomainData: [
        'scheme' => 'https', 'domain' => 'menu.example.test', 'path' => null,
    ])->create();
    $this->home = Page::factory()->site($this->site)->home()->withTranslations($this->language, slug: '/')->create();
    $this->pages = collect(['One', 'Two', 'Three', 'Four'])->mapWithKeys(fn (string $name): array => [
        $name => Page::factory()->site($this->site)->withTranslations($this->language, ['title' => $name, 'label' => $name], slug: '/' . strtolower($name))->create(['name' => $name]),
    ]);
});

/**
 * @param  array<array-key, mixed>  $children
 * @return array<string, mixed>
 */
function menuOrderItem(Page $page, array $children = []): array
{
    return [
        'label' => $page->name,
        'type' => NavigationItemType::Page->value,
        'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()],
        'children' => $children,
    ];
}

/**
 * Saves a menu whose keys sort in the opposite order to its items, as the editor's random keys may.
 *
 * @param  array<array-key, mixed>  $pages
 */
function menuOrderNavigation(Site $site, Language $language, array $pages): Navigation
{
    $keys = ['d0000000-0000-4000-8000-000000000001', 'c0000000-0000-4000-8000-000000000002', 'b0000000-0000-4000-8000-000000000003', 'a0000000-0000-4000-8000-000000000004'];

    return Navigation::factory()->site($site)->language($language)->create([
        'key' => 'ordered-menu',
        'items' => array_combine($keys, array_map(static fn (mixed $page): array => $page instanceof Page ? menuOrderItem($page) : [], $pages)),
    ]);
}

/** @return array<array-key, mixed> */
function menuOrderItems(Navigation $navigation): array
{
    $items = $navigation->items;

    return $items instanceof DataCollection ? $items->toArray() : [];
}

/** @return list<mixed> */
function menuOrderLabels(Navigation $navigation): array
{
    MySqlKeyOrder::store('navigations', 'items', $navigation->getKey());

    return array_column(menuOrderItems($navigation->refresh()), 'label');
}

it('keeps the order of a menu in the form, the list and the public menu after its last page is moved to the top', function (): void {
    $navigation = menuOrderNavigation($this->site, $this->language, $this->pages->values()->all());

    expect(menuOrderLabels($navigation))->toBe(['One', 'Two', 'Three', 'Four']);

    $form = livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()]);
    $items = $form->get('data.items');
    $last = array_key_last($items);

    $form->set('data.items', [$last => $items[$last], ...array_slice($items, 0, -1, true)])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(menuOrderLabels($navigation))->toBe(['Four', 'One', 'Two', 'Three'])
        ->and(array_column(livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])->get('data.items'), 'label'))->toBe(['Four', 'One', 'Two', 'Three'])
        ->and(array_column(ReorderNavigationItemsAction::treeFor($navigation), 'label'))->toBe(['Four', 'One', 'Two', 'Three']);

    livewire(ListNavigations::class)->assertSeeInOrder(['Four', 'One', 'Two']);

    auth()->logout();
    BuildNavigationRenderModelAction::flushPageCache();
    $public = $this->blade(
        '<x-capell-navigation::menu key="ordered-menu" :site="$site" :language="$language" :page="$home" :domain="$domain" />',
        ['site' => $this->site, 'language' => $this->language, 'home' => $this->home, 'domain' => $this->site->siteDomains()->firstOrFail()],
    );
    $links = HTMLDocument::createFromString((string) $public, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('nav a');

    expect(array_map(static fn (Element $link): string => basename((string) $link->getAttribute('href')), iterator_to_array($links)))->toBe(['four', 'one', 'two', 'three'])
        ->and((string) $public)->not->toContain('0000000-0000-4000-8000');
});

it('keeps the order set on the Menus screen, and puts it back', function (): void {
    $navigation = menuOrderNavigation($this->site, $this->language, $this->pages->values()->all());
    menuOrderLabels($navigation);
    $reorder = static function (array $positions) use ($navigation): void {
        $tree = ReorderNavigationItemsAction::treeFor($navigation->refresh());
        $references = array_keys($tree);
        ReorderNavigationItemsAction::run($navigation, array_merge(...array_map(static fn (int $position): array => [$references[$position] => $tree[$references[$position]]], $positions)));
    };

    $reorder([3, 0, 1, 2]);
    expect(menuOrderLabels($navigation))->toBe(['Four', 'One', 'Two', 'Three']);

    $reorder([1, 2, 3, 0]);
    expect(menuOrderLabels($navigation))->toBe(['One', 'Two', 'Three', 'Four']);
});

it('keeps the order of nested items', function (): void {
    [$one, $two, $three, $four] = $this->pages->values()->all();
    $navigation = Navigation::factory()->site($this->site)->language($this->language)->create(['items' => [
        'z-parent' => menuOrderItem($one, ['y-child' => menuOrderItem($two), 'x-child' => menuOrderItem($three)]),
        'a-parent' => menuOrderItem($four),
    ]]);

    expect(menuOrderLabels($navigation))->toBe(['One', 'Four']);

    $children = (array) data_get(menuOrderItems($navigation), 'z-parent.children');

    expect(array_column($children, 'label'))->toBe(['Two', 'Three'])
        ->and(array_keys($children))->toBe(['y-child', 'x-child']);
});

it('adds a page at the end of a menu', function (): void {
    [$one, $two, $three, $four] = $this->pages->values()->all();
    $navigation = menuOrderNavigation($this->site, $this->language, [$one, $two, $three, $four]);
    $five = Page::factory()->site($this->site)->withTranslations($this->language, ['label' => 'Five'], slug: '/five')->create(['name' => 'Five']);

    AddPageToNavigationAction::run($five, $navigation);
    menuOrderLabels($navigation);

    expect(array_column(array_column(array_values(menuOrderItems($navigation)), 'data'), 'pageable_id'))
        ->toBe([$one->getKey(), $two->getKey(), $three->getKey(), $four->getKey(), $five->getKey()]);
});

it('moves an item with the buttons of the menu editor when the menu has no keys of its own', function (): void {
    $navigation = Navigation::factory()->site($this->site)->language($this->language)->create(['items' => []]);
    // As a script, an import or a starter menu wrote it before every item held its key.
    DB::table('navigations')->where('id', $navigation->getKey())->update(['items' => json_encode(array_map(menuOrderItem(...), $this->pages->values()->all()))]);
    $form = livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()]);
    $keys = array_keys($form->get('data.items'));

    expect($keys)->toHaveCount(4)->each->toStartWith('item-');

    foreach (range(1, 3) as $step) {
        $form->callAction(TestAction::make('moveUp')->schemaComponent('items', schema: 'form')->arguments(['statePath' => 'data.items.' . $keys[3]]));
    }

    $form->call('save')->assertHasNoFormErrors();

    expect(menuOrderLabels($navigation))->toBe(['Four', 'One', 'Two', 'Three'])
        ->and(array_keys(menuOrderItems($navigation)))->toBe([$keys[3], $keys[0], $keys[1], $keys[2]]);
});

it('stores items and their children as lists, and each item holds its own key', function (): void {
    [$one, $two] = $this->pages->values()->all();
    $navigation = Navigation::factory()->site($this->site)->language($this->language)->create(['items' => [
        'first' => menuOrderItem($one, ['first' => menuOrderItem($two)]),
        'second' => ['key' => 'own-key'] + menuOrderItem($two),
        7 => menuOrderItem($one),
    ]]);
    $stored = json_decode((string) $navigation->getRawOriginal('items'), true);

    expect($stored)->toBeList()->toHaveCount(3)
        ->and(data_get($stored, '0.key'))->toBe('first')
        ->and(data_get($stored, '0.children'))->toBeList()
        ->and(data_get($stored, '0.children.0.key'))->toStartWith('item-')
        ->and(data_get($stored, '1.key'))->toBe('own-key')
        ->and(data_get($stored, '2.key'))->toStartWith('item-');
});

it('sees a new order as a change, and the order of settings inside an item as none', function (): void {
    $navigation = menuOrderNavigation($this->site, $this->language, $this->pages->values()->all());
    menuOrderLabels($navigation);
    $items = menuOrderItems($navigation);

    expect($navigation->fill(['items' => $items])->isDirty('items'))->toBeFalse()
        ->and($navigation->fill(['items' => array_reverse($items, true)])->isDirty('items'))->toBeTrue()
        ->and($navigation->fill(['items' => null])->isDirty('items'))->toBeTrue();
});

// Outcome: a long address is cut with "…" inside its row on a phone instead of pushing the page sideways
it('keeps a long link in the list of menu items on one line, with the whole text on the row', function (): void {
    $menu = menuOrderNavigation($this->site, $this->language, $this->pages->values()->all());
    $document = HTMLDocument::createFromString(livewire(EditNavigation::class, ['record' => $menu->getKey()])->html(), LIBXML_NOERROR);

    expect($document->querySelector('.fi-adjacency-list-item .capell-menu-name')?->getAttribute('title'))->not->toBeEmpty()
        ->and((string) file_get_contents(dirname(__DIR__, 5) . '/resources/css/menu-items.css'))
        ->toMatch('/\.capell-menu-address \{[^}]*text-overflow: ellipsis/');
});
