<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Actions\MovePageInNavigationAction;
use Capell\Navigation\Actions\RemovePageFromNavigationAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Extenders\NavigationNewPageFormExtender;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\LaravelData\DataCollection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('navigation');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->page()->default()->createOne();
    Layout::factory()->default()->createOne();
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
});

/** Signs in a person who holds exactly what Capell gives these default roles, each on its site. */
function menuWriter(Site $signedInTo, Site ...$sitesByRole): User
{
    $person = test()->createUser();
    assert($person instanceof User);

    foreach ($sitesByRole as $name => $site) {
        $grants = resolve(RoleTemplatePermissions::class)->permissionsFor(RoleTemplate::from((string) $name));

        foreach ($grants as $grant) {
            Permission::findOrCreate($grant, 'web');
        }

        $role = Role::query()->firstOrCreate(['name' => 'menu-' . $name, 'guard_name' => 'web']);
        $role->givePermissionTo($grants);
        $person->assignRoleForSite($site, $role);
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($signedInTo);
    test()->actingAs($person);

    return $person;
}

/** @return array{0: Site, 1: Page, 2: Navigation} */
function writerSite(string $menu = 'Main menu', bool $default = false): array
{
    $site = Site::factory()->withTranslations()->createOne(['default' => $default]);

    return [
        $site,
        Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Opening times']),
        Navigation::factory()->site($site)->create(['name' => $menu, 'language_id' => null, 'items' => [
            'home' => ['label' => 'Home', 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/'], 'children' => []],
            'contact' => ['label' => 'Contact', 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/contact'], 'children' => []],
        ]]),
    ];
}

/** @return list<string> */
function writerOutline(Navigation $menu): array
{
    $items = $menu->refresh()->items;

    $names = [];

    foreach ($items instanceof DataCollection ? $items->toArray() : (array) $items as $item) {
        $label = data_get($item, 'label');
        $names[] = data_get($item, 'type') === NavigationItemType::Page->value || ! is_string($label) ? 'PAGE' : $label;
    }

    return $names;
}

function writerAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('capell-navigation-page-menus', schema: 'form');
}

it('lets an Editor add, move and take out a page on its Menus tab, but not open the Menus screen', function (): void {
    [$site, $page, $menu] = writerSite();
    $editor = menuWriter($site, editor: $site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(writerAction('capellNavigationAddToMenu'), data: ['place' => 'after:home'])
        ->assertHasNoFormErrors();
    expect(writerOutline($menu))->toBe(['Home', 'PAGE', 'Contact']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(writerAction('capellNavigationMoveInMenu' . $menu->id), data: ['place' => 'start'])
        ->assertHasNoFormErrors();
    expect(writerOutline($menu))->toBe(['PAGE', 'Home', 'Contact']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(writerAction('capellNavigationRemoveFromMenu' . $menu->id));
    expect(writerOutline($menu))->toBe(['Home', 'Contact'])
        ->and(Gate::forUser($editor)->allows('update', $menu))->toBeFalse()
        ->and(NavigationResource::canViewAny())->toBeFalse()
        ->and(NavigationResource::canEdit($menu))->toBeFalse();
});

it('lets an Editor put a new page into a menu of the site, and offers no menu of another site', function (): void {
    [$site, , $menu] = writerSite(default: true);
    [, , $otherMenu] = writerSite('Other menu');
    menuWriter($site, editor: $site);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldExists(NavigationNewPageFormExtender::FIELD, static fn (Select $field): bool => array_keys($field->getOptions()) === [$menu->getKey()])
        ->fillForm(['name' => 'Smuggled', NavigationNewPageFormExtender::FIELD => $otherMenu->getKey()])
        ->callMountedAction();
    expect(Page::query()->where('name', 'Smuggled')->exists())->toBeFalse()
        ->and(writerOutline($otherMenu))->toBe(['Home', 'Contact']);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->fillForm(['name' => 'Prices', NavigationNewPageFormExtender::FIELD => $menu->getKey()])
        ->callMountedAction()
        ->assertHasNoFormErrors();
    expect(writerOutline($menu))->toBe(['Home', 'Contact', 'PAGE']);
});

it('refuses an Editor the menus of another site, a shared menu and a page of another site', function (string $otherRole): void {
    [$site, $page, $menu] = writerSite();
    [$otherSite, $otherPage, $otherMenu] = writerSite('Other menu');
    $shared = Navigation::factory()->create(['name' => 'Shared', 'site_id' => null, 'language_id' => null, 'items' => []]);
    // Signed in to the site where the person is an Editor: what they may do there must not count on the other one.
    $person = $otherRole === 'none' ? menuWriter($site, editor: $site) : menuWriter($site, editor: $site, author: $otherSite);

    foreach ([[$otherPage, $otherMenu], [$page, $otherMenu], [$otherPage, $menu], [$page, $shared]] as [$ofPage, $inMenu]) {
        $before = writerOutline($inMenu);

        expect(fn (): bool => AddPageToNavigationAction::run($ofPage, $inMenu, actor: $person))->toThrow(AuthorizationException::class)
            ->and(fn (): bool => MovePageInNavigationAction::run($ofPage, $inMenu, 'start', $person))->toThrow(AuthorizationException::class)
            ->and(fn () => RemovePageFromNavigationAction::run($ofPage, $inMenu, $person))->toThrow(AuthorizationException::class)
            ->and(writerOutline($inMenu))->toBe($before);
    }

    expect(AddPageToNavigationAction::run($page, $menu, actor: $person))->toBeTrue();
})->with(['no role there' => ['none'], 'an Author there' => ['author']]);

it('changes no menu for an Author, and says whom to ask', function (): void {
    [$site, $page, $menu] = writerSite(default: true);
    $editor = menuWriter($site, editor: $site);
    $editor->update(['name' => 'Erika Editor']);
    $author = menuWriter($site, author: $site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionDoesNotExist(writerAction('capellNavigationAddToMenu'))
        ->assertSeeText('menu or move it there')
        ->assertSeeText('Erika Editor')
        ->assertDontSeeText('Main menu');

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldHidden(NavigationNewPageFormExtender::FIELD)
        ->assertMountedActionModalSee(__('capell-navigation::generic.ask_for_menu_new_page'));

    expect(fn (): bool => AddPageToNavigationAction::run($page, $menu, actor: $author))->toThrow(AuthorizationException::class)
        ->and(writerOutline($menu))->toBe(['Home', 'Contact']);
});
