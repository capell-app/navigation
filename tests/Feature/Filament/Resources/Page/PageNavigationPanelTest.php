<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Extenders\NavigationPageSchemaExtender;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

use function Pest\Laravel\get;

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

test('the page editor sidebar names the menus that link to the page, with a link to add it to a menu', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->create();
    $otherPage = Page::factory()->site($site)->create();
    $main = pageMenusNavigation($site, $page, 'Main menu');
    pageMenusNavigation($site, $page, 'Footer menu');
    pageMenusNavigation($site, $otherPage, 'Unrelated menu');

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSeeInOrder([__('capell-navigation::generic.in_menus'), 'Footer menu', 'Main menu', __('capell-navigation::generic.add_to_menu')])
        ->assertSee(NavigationResource::getUrl('edit', ['record' => $main]), escape: false)
        ->assertSee(NavigationResource::getUrl('index'), escape: false)
        ->assertDontSee('Unrelated menu')
        ->assertDontSee(__('capell-navigation::generic.in_menus_none'));
});

test('the page editor sidebar says when no menu links to the page', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create();

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSeeInOrder([__('capell-navigation::generic.in_menus'), __('capell-navigation::generic.in_menus_none'), __('capell-navigation::generic.add_to_menu')]);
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
        ->assertSeeInOrder([__('capell-navigation::generic.in_menus'), 'Main menu'])
        ->assertDontSee(__('capell-navigation::generic.add_to_menu'));
});

test('navigation adds no page editor tab, only the sidebar line, and only for a saved page', function (): void {
    $extender = resolve(NavigationPageSchemaExtender::class);
    $tab = Tab::make('Existing');
    $schema = Schema::make()->model(Page::class);

    $sidebar = $extender->extendSidebarComponents($schema);

    expect($extender->extendTabs($schema, [$tab]))->toBe([$tab])
        ->and($sidebar)->toHaveCount(1)
        ->and($sidebar[0])->toBeInstanceOf(Group::class);

    $schema->components($sidebar);
    $schema->getComponents(withHidden: true);

    expect($sidebar[0]->isVisible())->toBeFalse();

    $schema->record(Page::factory()->createOne());
    expect($sidebar[0]->isVisible())->toBeTrue()
        ->and($extender->extendSidebarComponents(Schema::make()->model(Site::class)))->toBe([]);
});
