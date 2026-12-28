<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Components\Page\PageMenusSummary;
use Capell\Navigation\Filament\Extenders\NavigationPageSchemaExtender;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('navigation');

function pageMenusNavigation(Site $site, Page $page, string $name): Navigation
{
    return Navigation::factory()
        ->site($site)
        ->items([[
            'type' => NavigationItemType::Page->value,
            'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()],
            'children' => [],
        ]])
        ->create(['name' => $name]);
}

test('the Menus tab names the menus that link to the page and its place in them, with a button to add it to a menu', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->create();
    $otherPage = Page::factory()->site($site)->create();
    $main = pageMenusNavigation($site, $page, 'Main menu');
    pageMenusNavigation($site, $page, 'Footer menu');
    pageMenusNavigation($site, $otherPage, 'Unrelated menu')->update(['language_id' => null]);

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSeeInOrder([
            __('capell-admin::tab.seo_settings'),
            __('capell-navigation::generic.menus'),
            __('capell-navigation::generic.in_menu_top_level', ['menu' => 'Footer menu']),
            __('capell-navigation::generic.in_menu_top_level', ['menu' => 'Main menu']),
            __('capell-navigation::generic.add_to_menu'),
        ])
        ->assertSee(NavigationResource::getUrl('edit', ['record' => $main]), escape: false)
        ->assertDontSee('Unrelated menu')
        ->assertDontSee(__('capell-navigation::generic.in_menus_none'));
});

test('the Menus tab says when no menu links to the page', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create();

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSeeInOrder([__('capell-navigation::generic.menus'), __('capell-navigation::generic.in_menus_none'), __('capell-navigation::generic.add_to_menu')]);
});

test('the page editor still opens when its panel does not register the menu editor', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->create();
    pageMenusNavigation($site, $page, 'Main menu');
    $menuEditorRoutes = NavigationResource::getRouteBaseName() . '.';

    // The panel an application runs the page editor in may leave the menu editor out.
    $routes = new RouteCollection;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with((string) $route->getName(), $menuEditorRoutes)) {
            $routes->add($route);
        }
    }

    Route::setRoutes($routes);
    URL::setRoutes($routes);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->assertSeeInOrder([__('capell-navigation::generic.menus'), 'Main menu'])
        ->assertDontSee(__('capell-navigation::generic.add_to_menu'));
});

test('the Menus tab says under which item the page stands', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $services = Page::factory()->site($site)->create(['name' => 'Services']);
    $page = Page::factory()->site($site)->create();
    $item = static fn (Page $linked, array $children = []): array => [
        'type' => NavigationItemType::Page->value,
        'data' => ['pageable_id' => $linked->getKey(), 'pageable_type' => $linked->getMorphClass()],
        'children' => $children,
    ];
    Navigation::factory()->site($site)->items([$item($services, [$item($page)])])->create(['name' => 'Main menu']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText(__('capell-navigation::generic.in_menu_under', ['menu' => 'Main menu', 'item' => 'Services']));
});

test('the Menus tab is only for people who may see menus', function (array $extra, bool $sees): void {
    $grants = ['ViewAny:Page', 'View:Page', 'Update:Page', ...$extra];
    foreach ($grants as $grant) {
        Permission::findOrCreate($grant, 'web');
    }

    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    pageMenusNavigation($site, $page, 'Main menu');

    $user = test()->createUser();
    assert($user instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'page-menus-editor', 'guard_name' => 'web']);
    $role->givePermissionTo($grants);
    $user->assignRoleForSite($site, $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    test()->actingAs($user);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertOk();
    $line = __('capell-navigation::generic.in_menu_top_level', ['menu' => 'Main menu']);

    $sees ? $editor->assertSeeText($line) : $editor->assertDontSeeText($line)->assertDontSeeText(__('capell-navigation::generic.menus'));
    // Seeing a menu is not changing it.
    $editor->assertDontSeeText(__('capell-navigation::generic.add_to_menu'))
        ->assertDontSeeText(__('capell-navigation::generic.move_in_menu'));
})->with([
    'without menu rights' => [[], false],
    'may see menus' => [['ViewAny:Navigation', 'View:Navigation'], true],
]);

test('navigation adds a Menus tab after the others and nothing to the sidebar', function (): void {
    $extender = resolve(NavigationPageSchemaExtender::class);
    $tab = Tab::make('Existing');
    $schema = Schema::make()->model(Page::class);

    $tabs = $extender->extendTabs($schema, [$tab]);

    expect($tabs)->toHaveCount(2)
        ->and($tabs[0])->toBe($tab)
        ->and($tabs[1] instanceof Tab ? $tabs[1]->getLabel() : null)->toBe(__('capell-navigation::generic.menus'))
        ->and($extender->extendSidebarComponents($schema))->toBe([]);
});

test('the Menus tab waits until the page is saved', function (): void {
    test()->actingAsAdmin();

    expect(PageMenusSummary::isVisibleFor(new Page))->toBeFalse()
        ->and(PageMenusSummary::isVisibleFor(Page::factory()->createOne()))->toBeTrue();
});
