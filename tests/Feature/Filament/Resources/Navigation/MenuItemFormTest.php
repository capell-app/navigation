<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

use Spatie\LaravelData\DataCollection;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    $this->language = Language::factory()->default()->create();
    $this->site = Site::factory()->language($this->language)->withTranslations()->create();
    $this->page = Page::factory()->site($this->site)->withTranslations($this->language, slug: '/our-sourdough')->create(['name' => 'Our sourdough']);

    test()->actingAsAdmin();
});

/** @param array<string, mixed>|null $item */
function menuItemMenu(Site $site, ?array $item = null): Navigation
{
    return Navigation::factory()->site($site)->create(['language_id' => null, 'items' => $item === null ? [] : [$item]]);
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function menuItemForPage(Page $page, array $data = [], ?string $label = null): array
{
    return [
        'label' => $label,
        'type' => NavigationItemType::Page->value,
        'data' => ['site_id' => $page->site_id, 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(), ...$data],
        'children' => [],
    ];
}

function openMenuItem(Navigation $menu, string $action = 'edit'): Testable
{
    $test = livewire(EditNavigation::class, ['record' => $menu->getRouteKey()]);
    $key = array_key_first((array) $test->get('data.items'));

    return $test->mountAction(TestAction::make($action)->schemaComponent('items', schema: 'form')->arguments(
        $key === null ? [] : ['cachedRecordKey' => $key, 'statePath' => 'data.items.' . $key],
    ));
}

/** @return array<array-key, mixed> */
function savedMenuItem(Navigation $menu): array
{
    $items = $menu->refresh()->items;

    return $items instanceof DataCollection ? (array) array_first($items->toArray()) : [];
}

function menuItemSchema(Testable $test): Schema
{
    $page = $test->instance();
    assert($page instanceof EditNavigation);
    $schema = (fn (): ?Schema => $this->getMountedActionSchema())->call($page);
    assert($schema instanceof Schema);

    return $schema;
}

function menuItemOptionsAreOpen(Testable $test): bool
{
    $section = collect(menuItemSchema($test)->getFlatComponents())->first(fn (mixed $component): bool => $component instanceof Section);
    assert($section instanceof Section);

    return ! $section->isCollapsed();
}

/** @return array<int, string> the fields somebody sees before they open anything */
function openMenuItemFields(Testable $test): array
{
    $isShown = function (Component $component): bool {
        for ($parent = $component; $parent instanceof Component; $parent = $parent->getContainer()->getParentComponent()) {
            if ($parent->isHidden() || ($parent !== $component && $parent instanceof Section && $parent->isCollapsed())) {
                return false;
            }
        }

        return true;
    };

    return collect(menuItemSchema($test)->getFlatComponents())
        ->filter(fn (mixed $component): bool => $component instanceof Field && ! $component instanceof Hidden && $isShown($component))
        ->map(fn (Field $field): string => $field->getName())
        ->values()
        ->all();
}

it('asks for no more than the page or address and its name', function (string $action, NavigationItemType $type, array $fields): void {
    $menu = menuItemMenu($this->site, $action === 'add' ? null : menuItemForPage($this->page));

    $test = openMenuItem($menu, $action)->fillForm(['type' => $type->value]);

    expect(openMenuItemFields($test))->toBe($fields)
        ->and(count($fields))->toBeLessThanOrEqual(2);
})->with(['add', 'addChild', 'edit'])->with([
    'page' => [NavigationItemType::Page, ['pageable_id', 'label']],
    'address' => [NavigationItemType::Link, ['url', 'label']],
    'other site' => [NavigationItemType::ExternalLink, ['url', 'label']],
    'heading' => [NavigationItemType::Heading, ['label']],
]);

it('adds a page from the page alone, and shows the name it will follow', function (): void {
    $menu = menuItemMenu($this->site);
    $name = $this->page->translation->label ?? $this->page->name;

    openMenuItem($menu, 'add')
        ->fillForm(['data' => ['pageable_id' => $this->page->getKey()]])
        ->assertFormFieldExists('label', fn (TextInput $field): bool => $field->getPlaceholder() === $name)
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(savedMenuItem($menu))
        ->label->toBeNull()
        ->type->toBe(NavigationItemType::Page->value)
        ->is_visible->toBeTrue()
        ->data->toMatchArray([
            'pageable_id' => $this->page->getKey(),
            'pageable_type' => $this->page->getMorphClass(),
            'site_id' => $this->site->getKey(),
        ]);
});

it('swaps the page for an address and back with one link', function (): void {
    $menu = menuItemMenu($this->site);
    $link = fn (string $action, string $field): array => [
        TestAction::make('add')->schemaComponent('items', schema: 'form'),
        TestAction::make($action)->schemaComponent('navigationTypeFields.data.' . $field),
    ];

    $test = livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])
        ->callAction($link('typeAddress', 'pageable_id'));
    expect(openMenuItemFields($test))->toBe(['url', 'label']);

    $test->fillForm(['label' => 'Contact', 'data' => ['url' => '/contact']])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(savedMenuItem($menu))
        ->label->toBe('Contact')
        ->type->toBe(NavigationItemType::Link->value)
        ->data->toMatchArray(['url' => '/contact'])
        ->data->not->toHaveKey('pageable_id');
});

it('lets the name follow a changed page until somebody types another', function (?string $label, ?string $expected): void {
    $other = Page::factory()->site($this->site)->withTranslations($this->language)->create(['name' => 'Visit us']);
    $menu = menuItemMenu($this->site, menuItemForPage($this->page, label: $label));

    $test = openMenuItem($menu);
    $path = menuItemSchema($test)->getStatePath();

    $test->set($path . '.data.pageable_id', $other->getKey())
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(savedMenuItem($menu))
        ->label->toBe($expected)
        ->data->toMatchArray(['pageable_id' => $other->getKey()]);
})->with([
    'nothing typed' => [null, null],
    'the name of the page before' => ['Our sourdough', null],
    'a name of its own' => ['Bread', 'Bread'],
]);

it('keeps More options closed for an ordinary item', function (array $data): void {
    expect(menuItemOptionsAreOpen(openMenuItem(menuItemMenu($this->site, menuItemForPage($this->page, $data)))))->toBeFalse();
})->with([
    'as Add to menu stores it' => [[]],
    'as the form stores it' => [['target' => null, 'active_mode' => 'exact', 'visibility' => 'everyone', 'dropdown_layout' => 'dropdown', 'rel' => null, 'icon' => null, 'auto_children' => false]],
]);

it('opens More options by itself when something in it is set', function (array $item): void {
    $menu = menuItemMenu($this->site, array_replace_recursive(menuItemForPage($this->page), $item));

    expect(menuItemOptionsAreOpen(openMenuItem($menu)))->toBeTrue();
})->with([
    'hidden' => [['is_visible' => false]],
    'new tab' => [['data' => ['target' => '_blank']]],
    'section' => [['data' => ['active_mode' => 'starts_with']]],
    'audience' => [['data' => ['visibility' => 'authenticated']]],
    'relationship' => [['data' => ['rel' => 'nofollow']]],
    'layout' => [['data' => ['dropdown_layout' => 'mega']]],
    'icon' => [['data' => ['icon' => 'heroicon-o-home']]],
    'child pages' => [['data' => ['auto_children' => true]]],
]);

it('asks for what a chosen option needs', function (array $data, array $fields): void {
    $test = openMenuItem(menuItemMenu($this->site, menuItemForPage($this->page, $data)));

    expect(openMenuItemFields($test))->toContain(...$fields);
})->with([
    'a permission' => [['visibility' => 'ability'], ['ability']],
    'a role' => [['visibility' => 'role'], ['role']],
    'a mega menu' => [['dropdown_layout' => 'mega'], ['mega_columns', 'mega_panel_heading', 'mega_panel_description', 'mega_panel_url']],
    'an icon' => [['icon' => 'heroicon-o-home'], ['hide_label']],
]);

it('will not save an audience without its permission or role', function (string $audience): void {
    $menu = menuItemMenu($this->site, menuItemForPage($this->page, ['visibility' => $audience]));

    // An item with the audience and no name is shown to nobody on the site.
    $test = openMenuItem($menu);
    $path = menuItemSchema($test)->getStatePath();

    $test->callMountedAction()
        ->assertHasErrors([$path . '.data.' . $audience]);

    openMenuItem($menu)
        ->fillForm(['data' => [$audience => 'member']])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(savedMenuItem($menu)['data'])->toMatchArray(['visibility' => $audience, $audience => 'member']);
})->with(['ability', 'role']);

it('says that an audience hides the link and not the page', function (string $audience, bool $says): void {
    $test = openMenuItem(menuItemMenu($this->site, menuItemForPage($this->page, ['visibility' => $audience])));
    $info = __('capell-navigation::generic.visibility_info');

    $says ? $test->assertMountedActionModalSee($info) : $test->assertMountedActionModalDontSee($info);
})->with([
    'everyone' => ['everyone', false],
    'signed-in visitors' => ['authenticated', true],
    'a role' => ['role', true],
]);

it('loses nothing an owner set when only the name is changed', function (NavigationItemType $type, array $data): void {
    $item = $type === NavigationItemType::Page
        ? menuItemForPage($this->page, $data)
        : ['label' => 'Before', 'type' => $type->value, 'data' => $data, 'children' => []];
    $menu = menuItemMenu($this->site, [...$item, 'is_visible' => false]);

    openMenuItem($menu)
        ->fillForm(['label' => 'After'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(savedMenuItem($menu))
        ->label->toBe('After')
        ->is_visible->toBeFalse()
        ->data->toMatchArray($item['data']);
})->with([
    'page' => [NavigationItemType::Page, [
        'target' => '_blank', 'active_mode' => 'starts_with', 'visibility' => 'ability', 'ability' => 'view-prices', 'rel' => 'nofollow',
        'dropdown_layout' => 'mega', 'mega_columns' => 2, 'mega_panel_heading' => 'Bread', 'mega_panel_description' => 'Daily', 'mega_panel_url' => '/bread',
        'icon' => 'heroicon-o-home', 'hide_label' => true, 'auto_children' => true,
        'class' => 'is-loud', 'active_icon' => 'heroicon-s-home', 'component' => 'theme::item',
    ]],
    'address' => [NavigationItemType::Link, ['url' => '/contact', 'target' => '_blank', 'visibility' => 'role', 'role' => 'member', 'class' => 'is-loud']],
    'heading' => [NavigationItemType::Heading, ['icon' => 'heroicon-o-home', 'visibility' => 'guests', 'rel' => 'nofollow', 'class' => 'is-loud']],
]);

it('saves an item of a copied site without asking for the site again', function (): void {
    $copiedFrom = Site::factory()->withTranslations()->create();
    $menu = menuItemMenu($this->site, menuItemForPage($this->page, ['site_id' => $copiedFrom->getKey()]));

    openMenuItem($menu)
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect(savedMenuItem($menu)['data'])->toMatchArray(['pageable_id' => $this->page->getKey(), 'site_id' => $this->site->getKey()]);
});

it('tells pages of one name apart by address and marks a draft, as plain text', function (): void {
    $draft = Page::factory()->site($this->site)->withTranslations($this->language, slug: '/draft-sourdough')->create(['name' => 'Our <b>sourdough</b>', 'visible_from' => PublishSentinel::draftValue()]);

    openMenuItem(menuItemMenu($this->site), 'add')
        ->assertFormFieldExists('navigationTypeFields.data.pageable_id', function (Select $field) use ($draft): bool {
            expect($field->isHtmlAllowed())->toBeFalse()
                ->and($field->getOptions())->toMatchArray([
                    $this->page->getKey() => 'Our sourdough · /our-sourdough',
                    $draft->getKey() => 'Our <b>sourdough</b> · /draft-sourdough · Draft',
                ])
                ->and($field->getSearchResults('<b>'))->toBe([$draft->getKey() => 'Our <b>sourdough</b> · /draft-sourdough · Draft']);

            return true;
        });
});
