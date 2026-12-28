<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Actions\BuildNavigationRenderModelAction;
use Capell\Navigation\Actions\MovePageInNavigationAction;
use Capell\Navigation\Actions\RemovePageFromNavigationAction;
use Capell\Navigation\Data\NavigationRenderContextData;
use Capell\Navigation\Enums\NavigationCacheEnum;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\LaravelData\DataCollection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @param  array<array-key, array<string, mixed>>  $children
 * @return array<string, mixed>
 */
function placeLink(string $label, array $children = [], string $prefix = ''): array
{
    return ['label' => $label, 'type' => NavigationItemType::Link->value, 'data' => ['url' => $prefix . '/' . strtolower($label)], 'children' => $children];
}

/** @return array<string, array<string, mixed>> Home, Services (Prices (Offers), Team), Contact */
function placeItems(): array
{
    return [
        'home' => placeLink('Home'),
        'services' => placeLink('Services', [
            'prices' => placeLink('Prices', ['offers' => placeLink('Offers')]),
            'team' => placeLink('Team'),
        ]),
        'contact' => placeLink('Contact'),
    ];
}

/** @return list<mixed> the menu as names, a submenu as a list after its item, and PAGE for a page */
function placeOutline(Navigation $menu): array
{
    $outline = static function (array $items) use (&$outline): array {
        $names = [];

        foreach ($items as $item) {
            $names[] = $item['type'] === NavigationItemType::Page->value ? 'PAGE' : $item['label'];

            if ($item['children'] !== []) {
                $names[] = $outline($item['children']);
            }
        }

        return $names;
    };
    $items = $menu->refresh()->items;

    return $outline($items instanceof DataCollection ? $items->toArray() : (array) $items);
}

/** @return array{0: Site, 1: Page, 2: Navigation} */
function placeMenu(): array
{
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create(['name' => 'Opening times']);

    return [$site, $page, Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => placeItems()])];
}

function placeActor(): Authenticatable
{
    $actor = auth()->user();
    assert($actor instanceof Authenticatable);

    return $actor;
}

function placeAddAction(): TestAction
{
    return TestAction::make('capellNavigationAddToMenu')->schemaComponent('capell-navigation-page-menus', schema: 'form');
}

function placeMoveAction(Navigation $menu): TestAction
{
    return TestAction::make('capellNavigationMoveInMenu' . $menu->id)->schemaComponent('capell-navigation-page-menus', schema: 'form');
}

dataset('places', [
    'at the start' => ['start', ['PAGE', 'Home', 'Services', ['Prices', ['Offers'], 'Team'], 'Contact'], 'Main menu › this page, first'],
    'at the end' => ['end', ['Home', 'Services', ['Prices', ['Offers'], 'Team'], 'Contact', 'PAGE'], 'Main menu › this page, after Contact'],
    'after an item' => ['after:home', ['Home', 'PAGE', 'Services', ['Prices', ['Offers'], 'Team'], 'Contact'], 'Main menu › this page, after Home'],
    'inside an item without a submenu' => ['inside:home', ['Home', ['PAGE'], 'Services', ['Prices', ['Offers'], 'Team'], 'Contact'], 'Main menu › Home › this page, first'],
    'inside an item, at the end of its submenu' => ['inside:services', ['Home', 'Services', ['Prices', ['Offers'], 'Team', 'PAGE'], 'Contact'], 'Main menu › Services › this page, after Team'],
    'on the second level' => ['after:services/prices', ['Home', 'Services', ['Prices', ['Offers'], 'PAGE', 'Team'], 'Contact'], 'Main menu › Services › this page, after Prices'],
    'on the deepest level' => ['after:services/prices/offers', ['Home', 'Services', ['Prices', ['Offers', 'PAGE'], 'Team'], 'Contact'], 'Main menu › Services › Prices › this page, after Offers'],
]);

it('adds the page at the chosen place, shows the result first, and keeps the other items in order', function (string $place, array $outline, string $result): void {
    [, $page, $menu] = placeMenu();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeAddAction())
        ->assertSchemaStateSet(['place' => NavigationPlaces::END])
        ->fillForm(['place' => $place])
        ->assertMountedActionModalSee($result)
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-navigation::generic.added_to_menu', ['menu' => 'Main menu']));

    expect(placeOutline($menu))->toBe($outline);
})->with('places');

it('moves a page that is in the menu, with its settings and what stands under it', function (string $place, array $outline): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => [...placeItems(), 'own' => [
        'label' => 'Hours',
        'type' => NavigationItemType::Page->value,
        'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), 'class' => 'highlight'],
        'children' => [],
    ]]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(placeMoveAction($menu), data: ['place' => $place])
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-navigation::generic.moved_in_menu', ['menu' => 'Main menu']));

    expect(placeOutline($menu))->toBe($outline);

    $items = $menu->items instanceof DataCollection ? $menu->items->toArray() : (array) $menu->items;
    $own = NavigationPlaces::take($items, 'own')['item'];

    expect(data_get($own, 'label'))->toBe('Hours')
        ->and(data_get($own, 'data.class'))->toBe('highlight');
})->with('places');

it('lists every place in the order of the menu, indented by level', function (): void {
    $names = ['home' => 'Home', 'services' => 'Services', 'prices' => 'Prices', 'offers' => 'Offers', 'team' => 'Team', 'contact' => 'Contact'];
    $indent = "\u{2003}\u{2003}";

    expect(NavigationPlaces::options(placeItems(), $names))->toBe([
        'start' => 'At the start',
        'end' => 'At the end',
        'after:home' => 'After Home',
        'inside:home' => 'Inside Home',
        'after:services' => 'After Services',
        'inside:services' => 'Inside Services',
        'after:services/prices' => $indent . 'After Prices',
        'inside:services/prices' => $indent . 'Inside Prices',
        'after:services/prices/offers' => $indent . $indent . 'After Offers',
        'inside:services/prices/offers' => $indent . $indent . 'Inside Offers',
        'after:services/team' => $indent . 'After Team',
        'inside:services/team' => $indent . 'Inside Team',
        'after:contact' => 'After Contact',
        'inside:contact' => 'Inside Contact',
    ]);

    // One item: after it is the end. A submenu that fills itself takes no item of its own.
    expect(array_keys(NavigationPlaces::options(['home' => placeLink('Home')], $names)))->toBe(['start', 'end', 'inside:home'])
        ->and(array_keys(NavigationPlaces::options(['a' => ['data' => ['auto_children' => true]], 'b' => placeLink('B')], [])))->toBe(['start', 'end', 'after:a', 'after:b', 'inside:b']);
});

it('opens Move on the place the page has, and changes nothing when that is kept', function (): void {
    [, $page, $menu] = placeMenu();
    // First in a submenu with other items: no other place in the list says this.
    $own = ['label' => null, 'type' => NavigationItemType::Page->value, 'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()], 'children' => []];
    $menu->update(['items' => [...placeItems(), 'services' => placeLink('Services', ['own' => $own, 'team' => placeLink('Team')])]]);
    $writes = 0;
    Navigation::updated(static function () use (&$writes): void {
        $writes++;
    });

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeMoveAction($menu))
        ->assertSchemaStateSet(['place' => NavigationPlaces::CURRENT])
        ->assertMountedActionModalSee('Main menu › Services › this page, first')
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotNotified();

    expect($writes)->toBe(0)
        ->and(placeOutline($menu))->toBe(['Home', 'Services', ['PAGE', 'Team'], 'Contact']);

    // Naming the same place in other words writes nothing either.
    $menu->update(['items' => [...placeItems(), 'own' => $own]]);
    $writes = 0;
    MovePageInNavigationAction::run($page, $menu, NavigationPlaces::END, placeActor());

    expect($writes)->toBe(0);
});

it('offers no place beside or inside the page itself when it is mov', function (): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => [
        'label' => null,
        'type' => NavigationItemType::Page->value,
        'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()],
        'children' => ['below' => placeLink('Below')],
    ], ...placeItems()]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeMoveAction($menu))
        ->assertFormFieldExists('place', static function (Select $field): bool {
            $places = array_keys($field->getOptions());

            return in_array('after:home', $places, true) && array_filter($places, static fn (string $place): bool => str_contains($place, 'own') || str_contains($place, 'below')) === [];
        });

    // A hand-made request to put it into itself loses nothing.
    MovePageInNavigationAction::run($page, $menu, 'inside:own/below', placeActor());
    expect(placeOutline($menu))->toBe(['Home', 'Services', ['Prices', ['Offers'], 'Team'], 'Contact', 'PAGE', ['Below']]);
});

it('puts the page at the end of the same level, and says so, when the chosen item was removed meanwhile', function (): void {
    [, $page, $menu] = placeMenu();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeAddAction())
        ->fillForm(['place' => 'after:services/prices']);

    $items = [...placeItems(), 'services' => placeLink('Services', ['team' => placeLink('Team'), 'jobs' => placeLink('Jobs')])];
    Navigation::query()->whereKey($menu->id)->firstOrFail()->update(['items' => $items]);

    $editor->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(
            Notification::make()
                ->warning()
                ->title(__('capell-navigation::generic.added_to_menu', ['menu' => 'Main menu']))
                ->body(__('capell-navigation::generic.place_gone')),
        );

    expect(placeOutline($menu))->toBe(['Home', 'Services', ['Team', 'Jobs', 'PAGE'], 'Contact']);
});

it('goes to the end of the menu when the whole submenu was removed meanwhile', function (): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => array_diff_key(placeItems(), ['services' => true])]);

    expect(AddPageToNavigationAction::run($page, $menu, place: 'after:services/prices'))->toBeFalse()
        ->and(placeOutline($menu))->toBe(['Home', 'Contact', 'PAGE']);
});

it('finds the matching place in each language of the menu, and names a language that lacks the item', function (): void {
    $english = Language::factory()->english()->createOne();
    $german = Language::factory()->forCountry('Deutsch', 'de', 'de', 'de')->createOne();
    $site = Site::factory()->language($english)->withTranslations()->createOne();
    $page = Page::factory()->site($site)->createOne();
    $services = Page::factory()->site($site)->createOne(['name' => 'Services']);
    $page->translations()->forceDelete();

    foreach ([$english, $german] as $language) {
        Translation::factory()->translatable($page)->language($language)->createOne();
    }

    $servicesItem = static fn (string $label): array => ['label' => $label, 'type' => NavigationItemType::Page->value, 'data' => ['pageable_id' => $services->getKey(), 'pageable_type' => $services->getMorphClass()], 'children' => []];
    $menu = static fn (Language $language, array $items): Navigation => Navigation::factory()->site($site)->create(['name' => 'Main ' . $language->code, 'key' => 'main', 'language_id' => $language->getKey(), 'items' => $items]);
    $inEnglish = $menu($english, ['a' => $servicesItem('Services'), 'b' => placeLink('Contact')]);
    // The items have other keys, names and order here; the page they lead to is the same.
    $inGerman = $menu($german, ['x' => placeLink('Kontakt'), 'y' => $servicesItem('Leistungen'), 'z' => placeLink('Presse')]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(placeAddAction(), data: ['place' => 'after:b'])
        ->assertNotified(
            Notification::make()
                ->warning()
                ->title(__('capell-navigation::generic.added_to_menu', ['menu' => $inEnglish->name]))
                ->body(__('capell-navigation::generic.place_gone_in_language', ['languages' => $german->name])),
        );

    expect(placeOutline($inEnglish))->toBe(['PAGE', 'Contact', 'PAGE'])
        ->and(placeOutline($inGerman))->toBe(['Kontakt', 'PAGE', 'Presse', 'PAGE']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(placeMoveAction($inEnglish), data: ['place' => 'inside:a'])
        ->assertNotified(__('capell-navigation::generic.moved_in_menu', ['menu' => $inEnglish->name]));

    expect(placeOutline($inEnglish))->toBe(['PAGE', ['PAGE'], 'Contact'])
        ->and(placeOutline($inGerman))->toBe(['Kontakt', 'PAGE', ['PAGE'], 'Presse']);
});

it('follows the page or address of an item when its key names another item in the other language', function (): void {
    $from = ['a' => placeLink('Contact')];

    expect(NavigationPlaces::translate('after:a', $from, ['a' => placeLink('Press'), 'b' => placeLink('Contact')]))->toBe('after:b')
        ->and(NavigationPlaces::translate('after:a', $from, ['a' => placeLink('Kontakt')]))->toBe('after:a');
});

it("refuses another site's menu and a person who may not change the menu", function (): void {
    [, $page, $menu] = placeMenu();
    $before = placeOutline($menu);
    $otherMenu = Navigation::factory()->site(Site::factory()->withTranslations()->create())->create(['key' => 'other', 'language_id' => null, 'items' => placeItems()]);
    // A second menu, so that the window asks which.
    Navigation::factory()->site($page->site)->create(['key' => 'footer', 'language_id' => null, 'items' => []]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(placeAddAction(), data: ['menu' => 'other', 'place' => 'start']);

    $stranger = User::factory()->create();

    expect(placeOutline($otherMenu))->toBe($before)
        ->and(fn () => AddPageToNavigationAction::run($page, $menu, actor: $stranger, place: 'start'))->toThrow(AuthorizationException::class)
        ->and(fn () => MovePageInNavigationAction::run($page, $menu, 'start', $stranger))->toThrow(AuthorizationException::class)
        ->and(placeOutline($menu))->toBe($before);
});

it('fills the places from the menu that is chosen', function (): void {
    [$site, $page] = placeMenu();
    Navigation::factory()->site($site)->create(['name' => 'Footer menu', 'key' => 'zz-footer', 'language_id' => null, 'items' => ['legal' => placeLink('Legal'), 'press' => placeLink('Press')]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeAddAction())
        ->assertFormFieldHidden('place')
        ->fillForm(['menu' => 'zz-footer'])
        ->assertFormFieldExists('place', static fn (Select $field): bool => array_key_exists('after:legal', $field->getOptions()) && ! array_key_exists('after:home', $field->getOptions()));
});

it('shows visitors the new order at once when a page is moved', function (): void {
    [$site, $page, $menu] = placeMenu();
    AddPageToNavigationAction::run($page, $menu, place: 'end');
    $language = $site->language;
    $domain = $site->siteDomains->first();
    assert($language instanceof Language && $domain instanceof SiteDomain);
    $shown = static function () use ($menu, $page, $site, $language, $domain): array {
        // Each look is a visit of its own.
        app()->instance('request', Request::create('/'));

        return BuildNavigationRenderModelAction::run(new NavigationRenderContextData(
            navigation: $menu->refresh(),
            page: $page,
            site: $site,
            language: $language,
            siteDomain: $domain,
        ))->items->pluck('label')->all();
    };
    $names = $shown();
    $versionBefore = Cache::get(NavigationCacheEnum::RenderModelsVersion->value);

    MovePageInNavigationAction::run($page, $menu, 'start', placeActor());

    expect($names)->toHaveCount(4)
        ->and(array_slice($names, 0, 3))->toBe(['Home', 'Services', 'Contact'])
        ->and($shown())->toBe([$names[3], 'Home', 'Services', 'Contact'])
        // Stored copies are found by this version, so a new one leaves the old copies behind.
        ->and(Cache::get(NavigationCacheEnum::RenderModelsVersion->value))->not->toBe($versionBefore);
});

function placeRemoveAction(Navigation $menu): TestAction
{
    return TestAction::make('capellNavigationRemoveFromMenu' . $menu->id)->schemaComponent('capell-navigation-page-menus', schema: 'form');
}

/**
 * Signs in a person who may edit pages and see menus on the site, with these rights besides.
 *
 * @param  list<string>  $extra
 */
function placeEditorWith(Site $site, array $extra): User
{
    $grants = ['ViewAny:Page', 'View:Page', 'Update:Page', 'ViewAny:Navigation', 'View:Navigation', ...$extra];

    foreach ($grants as $grant) {
        Permission::findOrCreate($grant, 'web');
    }

    $editor = test()->createUser();
    assert($editor instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'menu-editor', 'guard_name' => 'web']);
    $role->givePermissionTo($grants);
    $editor->assignRoleForSite($site, $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    test()->actingAs($editor);

    return $editor;
}

/**
 * @param  array<array-key, array<string, mixed>>  $children
 * @return array<string, mixed>
 */
function placePageItem(Page $page, array $children = []): array
{
    return ['label' => null, 'type' => NavigationItemType::Page->value, 'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()], 'children' => $children];
}

it('takes the page out of a menu after a question, and keeps the page and the other items', function (): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => placePageItem($page), ...placeItems()]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeRemoveAction($menu))
        ->assertMountedActionModalSee(['Take this page out of Main menu?', 'The page itself stays.'])
        ->assertMountedActionModalDontSee('under it')
        ->callMountedAction()
        ->assertNotified(__('capell-navigation::generic.removed_from_menu', ['menu' => 'Main menu']))
        ->assertSeeText(__('capell-navigation::generic.in_menus_none'))
        ->assertDontSeeHtml('capellNavigationRemoveFromMenu');

    expect(placeOutline($menu))->toBe(['Home', 'Services', ['Prices', ['Offers'], 'Team'], 'Contact'])
        ->and($page->fresh())->not->toBeNull();
});

it('offers Remove for a menu that holds nothing but the page', function (): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => placePageItem($page)]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionDoesNotExist(placeMoveAction($menu))
        ->callAction(placeRemoveAction($menu));

    expect(placeOutline($menu))->toBe([]);
});

it('says how many items stand under the page and moves them up to its place', function (): void {
    [, $page, $menu] = placeMenu();
    $under = ['prices' => placeLink('Prices', ['offers' => placeLink('Offers')]), 'team' => placeLink('Team')];
    $menu->update(['items' => ['home' => placeLink('Home', ['own' => placePageItem($page, $under), 'jobs' => placeLink('Jobs')]), 'contact' => placeLink('Contact')]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(placeRemoveAction($menu))
        ->assertMountedActionModalSee('3 items stand under it and move up to its place.')
        ->callMountedAction();

    expect(placeOutline($menu))->toBe(['Home', ['Prices', ['Offers'], 'Team', 'Jobs'], 'Contact']);
});

it('loses no item when the page stands in the menu twice or the items are only numbered', function (): void {
    [, $page, $menu] = placeMenu();
    $items = [
        placeLink('Home'),
        placePageItem($page, [placeLink('Prices'), placePageItem($page, [placeLink('Offers')]), placeLink('Team')]),
        placeLink('Contact', [placePageItem($page)]),
    ];

    expect(NavigationPlaces::countUnder($items, $page))->toBe(3);

    $menu->update(['items' => $items]);
    RemovePageFromNavigationAction::run($page, $menu, placeActor());

    expect(placeOutline($menu))->toBe(['Home', 'Prices', 'Offers', 'Team', 'Contact']);
});

it('takes the page out of each language of the menu', function (): void {
    $english = Language::factory()->english()->createOne();
    $german = Language::factory()->forCountry('Deutsch', 'de', 'de', 'de')->createOne();
    $site = Site::factory()->language($english)->withTranslations()->createOne();
    $page = Page::factory()->site($site)->createOne();
    $menu = static fn (Language $language, string $label): Navigation => Navigation::factory()->site($site)->create(['name' => 'Main ' . $language->code, 'key' => 'main', 'language_id' => $language->getKey(), 'items' => ['own' => placePageItem($page, ['below' => placeLink($label)])]]);
    $inEnglish = $menu($english, 'Team');
    $inGerman = $menu($german, 'Mannschaft');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction(placeRemoveAction($inEnglish));

    expect(placeOutline($inEnglish))->toBe(['Team'])
        ->and(placeOutline($inGerman))->toBe(['Mannschaft']);
});

it('offers no Remove to a person who may not change the menu, and refuses a request made by hand', function (): void {
    [$site, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => placePageItem($page, ['below' => placeLink('Below')])]]);
    $viewer = placeEditorWith($site, []);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText(__('capell-navigation::generic.in_menu_top_level', ['menu' => 'Main menu']))
        ->assertDontSeeText(__('capell-navigation::generic.remove_from_menu_heading', ['menu' => 'Main menu']))
        ->assertActionDoesNotExist(placeRemoveAction($menu));

    // What a browser would send for a button that is not there.
    try {
        $editor->call('mountAction', 'capellNavigationRemoveFromMenu' . $menu->id, [], ['schemaComponent' => 'form.capell-navigation-page-menus'])
            ->call('callMountedAction');
    } catch (Throwable) {
        // Refused aloud is as good as ignored: what counts is the menu below.
    }

    expect(fn () => RemovePageFromNavigationAction::run($page, $menu, $viewer))->toThrow(AuthorizationException::class)
        ->and(placeOutline($menu))->toBe(['PAGE', ['Below']]);
});

it('changes nothing when the right to change the menu was withdrawn while the question was open', function (bool $withdrawn, array $outline): void {
    [$site, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => placePageItem($page)]]);
    placeEditorWith($site, ['Update:Navigation']);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->mountAction(placeRemoveAction($menu));

    if ($withdrawn) {
        Role::findByName('menu-editor', 'web')->revokePermissionTo('Update:Navigation');
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        auth()->user()?->unsetRelations();
    }

    try {
        $editor->call('callMountedAction');
    } catch (Throwable) {
        // As above.
    }

    expect(placeOutline($menu))->toBe($outline);
})->with([
    'still has it' => [false, []],
    'withdrawn' => [true, ['PAGE']],
]);

it('shows visitors the menu without the page at once', function (): void {
    [$site, $page, $menu] = placeMenu();
    AddPageToNavigationAction::run($page, $menu, place: 'start');
    $language = $site->language;
    $domain = $site->siteDomains->first();
    assert($language instanceof Language && $domain instanceof SiteDomain);
    $shown = static function () use ($menu, $page, $site, $language, $domain): array {
        app()->instance('request', Request::create('/'));

        return BuildNavigationRenderModelAction::run(new NavigationRenderContextData(
            navigation: $menu->refresh(),
            page: $page,
            site: $site,
            language: $language,
            siteDomain: $domain,
        ))->items->pluck('label')->all();
    };
    expect($shown())->toHaveCount(4);
    $versionBefore = Cache::get(NavigationCacheEnum::RenderModelsVersion->value);

    RemovePageFromNavigationAction::run($page, $menu, placeActor());

    expect($shown())->toBe(['Home', 'Services', 'Contact'])
        ->and(Cache::get(NavigationCacheEnum::RenderModelsVersion->value))->not->toBe($versionBefore);
});

/** @return array<array-key, mixed> the menu's only item */
function placeOnlyItem(Navigation $menu): array
{
    $items = $menu->refresh()->items;
    $items = $items instanceof DataCollection ? $items->toArray() : (array) $items;
    expect($items)->toHaveCount(1);
    $item = reset($items);
    assert(is_array($item));

    return $item;
}

it('shows an item that moves up only to the people who could see it under the page', function (bool $pageShown, array $pageAudience, array $ownAudience, array $audience, bool $isVisible): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => [
        'label' => null,
        'type' => NavigationItemType::Page->value,
        'is_visible' => $pageShown,
        'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), ...$pageAudience],
        'children' => ['below' => ['label' => 'Below', 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/below', ...$ownAudience], 'children' => []]],
    ]]]);

    RemovePageFromNavigationAction::run($page, $menu, placeActor());

    $moved = placeOnlyItem($menu);
    $data = $moved['data'];
    assert(is_array($data));

    expect($moved['label'])->toBe('Below')
        ->and($moved['is_visible'])->toBe($isVisible)
        ->and(array_intersect_key($data, ['visibility' => true, 'ability' => true, 'role' => true]))->toEqual($audience);
})->with([
    'everyone' => [true, [], [], [], true],
    'a hidden page' => [false, [], [], [], false],
    'people who are signed in' => [true, ['visibility' => 'authenticated'], ['visibility' => 'everyone'], ['visibility' => 'authenticated'], true],
    'one role' => [true, ['visibility' => 'role', 'role' => 'member'], [], ['visibility' => 'role', 'role' => 'member'], true],
    'one ability' => [true, ['visibility' => 'ability', 'ability' => 'read-club'], [], ['visibility' => 'ability', 'ability' => 'read-club'], true],
    'the audience it has already' => [true, ['visibility' => 'authenticated'], ['visibility' => 'authenticated'], ['visibility' => 'authenticated'], true],
    'two different audiences' => [true, ['visibility' => 'authenticated'], ['visibility' => 'role', 'role' => 'member'], ['visibility' => 'role', 'role' => 'member'], false],
]);

it('keeps what stood under a page in the bin hidden when the page is deleted for good', function (bool $fromBin, bool $isVisible): void {
    [, $page, $menu] = placeMenu();
    $menu->update(['items' => ['own' => placePageItem($page, ['below' => placeLink('Below')])]]);

    if ($fromBin) {
        $page->delete();
    }

    $page->forceDelete();

    $moved = placeOnlyItem($menu);

    expect($moved['label'])->toBe('Below')
        ->and($moved['is_visible'])->toBe($isVisible);
})->with([
    'from the bin' => [true, false],
    'at once' => [false, true],
]);
