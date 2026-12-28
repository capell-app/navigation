<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Filament\Resources\Navigations\Pages\CreateNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Livewire;
use Spatie\LaravelData\DataCollection;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function addToMenuAction(): TestAction
{
    return TestAction::make('capellNavigationAddToMenu')->schemaComponent('capell-navigation-page-menus', schema: 'form');
}

/** @return list<mixed> */
function addToMenuPageIds(Navigation $menu): array
{
    $items = $menu->refresh()->items;
    $items = $items instanceof DataCollection ? $items->toArray() : (array) $items;

    return array_values(array_map(fn (mixed $item): mixed => data_get($item, 'data.pageable_id'), $items));
}

function denyMenuUpdates(Navigation ...$menus): void
{
    // The signed-in super admin may update every menu, so deny ahead of that rule.
    $gate = resolve(GateContract::class);
    $beforeCallbacks = new ReflectionProperty($gate, 'beforeCallbacks');
    $beforeCallbacks->setValue($gate, [
        fn (Authenticatable $user, string $ability, array $arguments): ?bool => $ability === 'update'
            && ($arguments[0] ?? null) instanceof Navigation
            && collect($menus)->contains(fn (Navigation $menu): bool => $menu->is($arguments[0])) ? false : null,
        ...(array) $beforeCallbacks->getValue($gate),
    ]);
}

it('adds the page to the only menu of its site in one click', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $menu = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => []]);
    $other = Navigation::factory()->site(Site::factory()->withTranslations()->create())->create(['language_id' => null, 'items' => []]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(addToMenuAction())
        ->assertNotified(__('capell-navigation::generic.added_to_menu', ['menu' => 'Main menu']));

    expect(addToMenuPageIds($menu))->toBe([$page->getKey()])
        ->and(addToMenuPageIds($other))->toBe([]);
});

it('asks which menu when there is more than one', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $main = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'key' => 'main', 'language_id' => null, 'items' => []]);
    $footer = Navigation::factory()->site($site)->create(['name' => 'Footer menu', 'key' => 'footer', 'language_id' => null, 'items' => []]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(addToMenuAction(), data: ['menu' => 'footer'])
        ->assertHasNoFormErrors();

    expect(addToMenuPageIds($footer))->toBe([$page->getKey()])
        ->and(addToMenuPageIds($main))->toBe([]);
});

it('offers no add button, and adds nothing when called, for a person who may not update the menu', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $menu = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => []]);
    denyMenuUpdates($menu);

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSee(__('capell-navigation::generic.add_to_menu'))
        ->assertDontSee(NavigationResource::getUrl('index'), escape: false);

    expect(fn () => $component->callAction(addToMenuAction()))->toThrow(Exception::class)
        ->and(addToMenuPageIds($menu))->toBe([]);
});

it('adds nothing when permission is taken away after the button was shown', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $menu = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => []]);

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee(__('capell-navigation::generic.add_to_menu'));
    denyMenuUpdates($menu);
    $component->call('mountAction', 'capellNavigationAddToMenu', [], ['schemaComponent' => 'form.capell-navigation-page-menus']);

    expect(addToMenuPageIds($menu))->toBe([]);
});

it('shows the Page field straight away with the menu site filled in and page names readable', function (): void {
    $site = Site::factory()->withTranslations()->create();
    Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create(['name' => 'Opening times']);

    Livewire::test(CreateNavigation::class)
        ->fillForm(['name' => 'Main menu', 'site_id' => $site->getKey()])
        ->mountAction(TestAction::make('add')->schemaComponent('items', schema: 'form'))
        ->assertSchemaStateSet(fn (array $state): bool => filter_var(data_get($state, 'data.site_id'), FILTER_VALIDATE_INT) === $site->getKey())
        ->assertFormFieldVisible('navigationTypeFields.data.pageable_id')
        ->assertFormFieldExists('navigationTypeFields.data.pageable_id', function (Select $field) use ($page): bool {
            $option = collect($field->getOptions())->get($page->getKey());

            return ! $field->isNative() && ! $field->isHtmlAllowed() && is_string($option) && str_starts_with($option, 'Opening times');
        });
});

it('keeps the page of an item added in the menu editor through later edits', function (): void {
    $site = Site::factory()->withTranslations()->create();
    Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $menu = Navigation::factory()->site($site)->create(['language_id' => null, 'items' => []]);

    Livewire::test(EditNavigation::class, ['record' => $menu->getRouteKey()])
        ->mountAction(TestAction::make('add')->schemaComponent('items', schema: 'form'))
        ->fillForm(['type' => 'page', 'data' => ['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey()]])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    foreach ([1, 2] as $edit) {
        $items = $menu->refresh()->items;
        $uuid = array_key_first($items instanceof DataCollection ? $items->toArray() : (array) $items);

        Livewire::test(EditNavigation::class, ['record' => $menu->getRouteKey()])
            ->mountAction(TestAction::make('edit')->schemaComponent('items', schema: 'form')->arguments(['cachedRecordKey' => $uuid, 'statePath' => 'data.items.' . $uuid]))
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->call('save')
            ->assertHasNoFormErrors();

        expect(addToMenuPageIds($menu))->toEqual([$page->getKey()]);
    }
});

it('adds to no other menu when the chosen one is deleted before submitting', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $main = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'key' => 'main', 'language_id' => null, 'items' => []]);
    $footer = Navigation::factory()->site($site)->create(['name' => 'Footer menu', 'key' => 'footer', 'language_id' => null, 'items' => []]);

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(addToMenuAction())
        ->fillForm(['menu' => 'footer']);
    $footer->delete();
    $component->callMountedAction()
        ->assertNotified(__('capell-navigation::generic.add_to_menu_missing'));

    expect(addToMenuPageIds($main))->toBe([]);
});
