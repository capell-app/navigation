<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Filament\Extenders\NavigationNewPageFormExtender;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return list<mixed> */
function newPageMenuItems(Navigation $menu): array
{
    $items = $menu->refresh()->items;
    $items = is_object($items) && method_exists($items, 'toArray') ? $items->toArray() : (array) $items;

    return array_values($items);
}

it('adds the new page to the end of the chosen menu', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();
    $existing = Page::factory()->site($site)->create();
    $menu = Navigation::factory()->site($site)->create([
        'name' => 'Main menu',
        'language_id' => null,
        'items' => [
            'first' => ['label' => null, 'type' => 'page', 'data' => ['site_id' => $site->getKey(), 'pageable_id' => $existing->getKey(), 'pageable_type' => $existing->getMorphClass()], 'children' => []],
        ],
    ]);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible(NavigationNewPageFormExtender::FIELD)
        ->fillForm(['name' => 'Opening times', NavigationNewPageFormExtender::FIELD => $menu->getKey()])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $page = Page::query()->where('name', 'Opening times')->sole();
    $items = newPageMenuItems($menu);

    expect($items)->toHaveCount(2)
        ->and(data_get($items, '1.data.pageable_id'))->toEqual($page->getKey())
        ->and(data_get($items, '1.data.pageable_type'))->toBe($page->getMorphClass());
});

it('hides Show in menu when the site has no menus', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);
    Navigation::factory()->site(Site::factory()->withTranslations()->createOne())->create(['language_id' => null, 'items' => []]);
    Layout::factory()->default()->createOne();

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldHidden(NavigationNewPageFormExtender::FIELD);
});

it('refuses a menu of another site sent through the visible Show in menu field', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();
    Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => []]);
    $otherMenu = Navigation::factory()->site(Site::factory()->withTranslations()->createOne())->create(['language_id' => null, 'items' => []]);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible(NavigationNewPageFormExtender::FIELD)
        ->fillForm(['name' => 'Smuggled', NavigationNewPageFormExtender::FIELD => $otherMenu->getKey()])
        ->callMountedAction();

    expect(Page::query()->where('name', 'Smuggled')->exists())->toBeFalse()
        ->and(newPageMenuItems($otherMenu))->toBe([]);
});

it('offers only menus the person may update and refuses another one', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();
    $allowed = Navigation::factory()->site($site)->create(['name' => 'Footer', 'language_id' => null, 'items' => []]);
    $locked = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => []]);
    // The signed-in super admin may update every menu, so deny the main menu ahead of that rule.
    $gate = app(GateContract::class);
    $beforeCallbacks = new ReflectionProperty($gate, 'beforeCallbacks');
    $beforeCallbacks->setValue($gate, [
        fn (Authenticatable $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Navigation && $arguments[0]->is($locked) ? false : null,
        ...(array) $beforeCallbacks->getValue($gate),
    ]);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible(NavigationNewPageFormExtender::FIELD)
        ->assertFormFieldExists(NavigationNewPageFormExtender::FIELD, fn (Select $field): bool => array_keys($field->getOptions()) === [$allowed->getKey()])
        ->fillForm(['name' => 'Opening hours', NavigationNewPageFormExtender::FIELD => $locked->getKey()])
        ->callMountedAction();

    expect(Page::query()->where('name', 'Opening hours')->exists())->toBeFalse()
        ->and(newPageMenuItems($locked))->toBe([])
        ->and(fn () => AddPageToNavigationAction::run(Page::factory()->site($site)->create(), $locked, actor: User::factory()->create()))
        ->toThrow(AuthorizationException::class)
        ->and(newPageMenuItems($locked))->toBe([]);
});

it('puts the new page at the chosen place, and asks where only for a menu that holds something', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();
    $link = static fn (string $label, array $children = []): array => ['label' => $label, 'type' => 'link', 'data' => ['url' => '/' . $label], 'children' => $children];
    $menu = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => ['services' => $link('Services', ['prices' => $link('Prices'), 'team' => $link('Team')])]]);
    $empty = Navigation::factory()->site($site)->create(['name' => 'Footer', 'language_id' => null, 'items' => []]);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldHidden(NavigationNewPageFormExtender::PLACE_FIELD)
        ->fillForm([NavigationNewPageFormExtender::FIELD => $empty->getKey()])
        ->assertFormFieldHidden(NavigationNewPageFormExtender::PLACE_FIELD)
        ->fillForm(['name' => 'Opening times', NavigationNewPageFormExtender::FIELD => $menu->getKey()])
        ->assertFormFieldVisible(NavigationNewPageFormExtender::PLACE_FIELD)
        ->assertSchemaStateSet([NavigationNewPageFormExtender::PLACE_FIELD => NavigationPlaces::END])
        ->fillForm([NavigationNewPageFormExtender::PLACE_FIELD => 'after:services/prices'])
        ->assertMountedActionModalSee('Main menu › Services › this page, after Prices')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $page = Page::query()->where('name', 'Opening times')->sole();

    $items = newPageMenuItems($menu);

    expect($items)->toHaveCount(1)
        ->and(data_get($items, '0.children.*.type'))->toBe(['link', 'page', 'link'])
        ->and(data_get($items, '0.children.*.data.pageable_id'))->toContainEqual($page->getKey());
});
