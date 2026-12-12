<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\ReorderNavigationItemsAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

use Spatie\LaravelData\DataCollection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    Language::factory()->default()->create();
});

/**
 * @param  list<array<string, mixed>>  $children
 * @return array<string, mixed>
 */
function reorderTestLink(string $label, array $children = []): array
{
    return ['label' => $label, 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/' . strtolower($label)], 'children' => $children];
}

/** @return list<array<string, mixed>> */
function reorderTestItems(Navigation $navigation): array
{
    $items = $navigation->refresh()->items;
    $items = $items instanceof DataCollection ? $items->toArray() : (array) $items;

    /** @var list<array<string, mixed>> $list */
    $list = array_values($items);

    return $list;
}

/** @return list<mixed> */
function reorderTestLabels(Navigation $navigation): array
{
    return array_column(reorderTestItems($navigation), 'label');
}

it('reorders a menu from the Menus screen without opening the menu', function (): void {
    test()->actingAsAdmin();
    $navigation = Navigation::factory()->create(['items' => [reorderTestLink('Home'), reorderTestLink('About'), reorderTestLink('Contact')]]);
    $tree = ReorderNavigationItemsAction::treeFor($navigation);
    [$home, $about, $contact] = array_keys($tree);

    livewire(ListNavigations::class)
        ->mountTableAction('reorder', $navigation->getKey())
        ->assertSchemaStateSet(['items' => $tree], 'mountedActionSchema0')
        // Dragging replaces the whole tree, as the browser does.
        ->set('mountedActions.0.data.items', [$contact => $tree[$contact], $home => $tree[$home], $about => $tree[$about]])
        ->callMountedTableAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-navigation::navigation.reorder.saved'));

    expect(reorderTestLabels($navigation))->toBe(['Contact', 'Home', 'About']);
});

it('keeps each item exactly as saved, whatever the browser sends back', function (): void {
    // Catches: a reorder request that rewrites a label or link, or drops an item.
    $navigation = Navigation::factory()->create(['items' => [reorderTestLink('Home'), reorderTestLink('About', [reorderTestLink('Team')])]]);
    $tree = ReorderNavigationItemsAction::treeFor($navigation);
    [$home, $about] = array_keys($tree);
    /** @var array<string, mixed> $aboutChildren */
    $aboutChildren = $tree[$about]['children'];
    $team = (string) array_key_first($aboutChildren);

    // Team moves to the top level and a forged label is ignored.
    ReorderNavigationItemsAction::run($navigation, [
        $team => ['label' => 'Forged', 'data' => ['url' => 'https://evil.example'], 'children' => []],
        $home => ['children' => []],
        $about => ['children' => []],
    ]);

    $saved = reorderTestItems($navigation);

    expect(array_column($saved, 'label'))->toBe(['Team', 'Home', 'About'])
        ->and(data_get($saved, '0.data.url'))->toBe('/team')
        ->and(data_get($saved, '2.children'))->toBe([]);

    expect(fn () => ReorderNavigationItemsAction::run($navigation, [$home => ['children' => []]]))
        ->toThrow(ValidationException::class);
    expect(reorderTestLabels($navigation))->toBe(['Team', 'Home', 'About']);
});

it('offers Reorder only to people who can change the menu', function (): void {
    // A menu shared by every site, so the person can see it but not change it.
    $navigation = Navigation::factory()->create(['site_id' => null, 'items' => [reorderTestLink('Home')]]);

    foreach (['ViewAny:Navigation', 'View:Navigation'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAs(test()->createUserWithPermission(['ViewAny:Navigation', 'View:Navigation']));

    livewire(ListNavigations::class)
        ->assertTableActionHidden('reorder', $navigation->getKey());
});

/**
 * Signs in an editor who holds only the given grants, on one site.
 *
 * @param  list<string>  $grants
 */
function actAsMenuSiteEditor(Site $site, array $grants): void
{
    $user = test()->createUser();
    assert($user instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'menu-reorder-editor', 'guard_name' => 'web']);

    foreach ($grants as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $user->assignRoleForSite($site, $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    test()->actingAs($user);
}

it('refuses a reorder from someone who cannot change the menu', function (): void {
    // Catches: the Reorder save running without the menu's update permission.
    $site = Site::factory()->create();
    $navigation = Navigation::factory()->site($site)->create(['items' => [reorderTestLink('Home'), reorderTestLink('About')]]);
    $tree = ReorderNavigationItemsAction::treeFor($navigation);
    [$home, $about] = array_keys($tree);

    actAsMenuSiteEditor($site, ['ViewAny:Navigation', 'View:Navigation']);

    livewire(ListNavigations::class)
        ->assertCanSeeTableRecords([$navigation])
        ->assertTableActionHidden('reorder', $navigation->getKey())
        // A hand-made request for the hidden action is refused on the server as well.
        ->call('mountAction', 'reorder', [], ['table' => true, 'recordKey' => (string) $navigation->getKey()])
        ->set('mountedActions.0.data.items', [$about => $tree[$about], $home => $tree[$home]])
        ->call('callMountedAction')
        ->assertNotNotified(__('capell-navigation::navigation.reorder.saved'));

    expect(reorderTestLabels($navigation))->toBe(['Home', 'About']);
});

it('refuses a reorder of a menu on a site the person is not assigned to', function (): void {
    // Catches: a menu editor on one site reordering another site's menu.
    $assignedSite = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $navigation = Navigation::factory()->site($otherSite)->create(['items' => [reorderTestLink('Home'), reorderTestLink('About')]]);
    $tree = ReorderNavigationItemsAction::treeFor($navigation);
    [$home, $about] = array_keys($tree);

    actAsMenuSiteEditor($assignedSite, ['ViewAny:Navigation', 'View:Navigation', 'Update:Navigation']);

    expect(fn () => livewire(ListNavigations::class)
        ->callTableAction('reorder', $navigation->getKey(), data: ['items' => [$about => $tree[$about], $home => $tree[$home]]]))
        ->toThrow(ActionNotResolvableException::class);

    expect(reorderTestLabels($navigation))->toBe(['Home', 'About']);
});
