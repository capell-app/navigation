<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

use Saade\FilamentAdjacencyList\Forms\Components\AdjacencyList;

uses(CreatesAdminUser::class)->group('navigation');

beforeEach(function (): void {
    Language::factory()->default()->create();
    test()->actingAsAdmin();

    [$this->first, $this->second] = [(string) Str::uuid(), (string) Str::uuid()];
    $item = fn (string $label): array => [
        'type' => NavigationItemType::Link->value,
        'label' => $label,
        'data' => ['url' => 'https://example.com'],
    ];
    $this->menu = Navigation::factory()
        ->items([$this->first => $item('First'), $this->second => $item('Second')])
        ->create(['name' => 'Main', 'key' => 'main']);
});

/** The rows of the menu's item list, as the editor page draws them. */
function menuItemListDocument(Navigation $menu): HTMLDocument
{
    $html = livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])->assertSuccessful()->html();

    return HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
}

/**
 * Class names written in a Blade view: in class attributes and in the arrays given to @class. Filament's own
 * `fi-` classes are styled by Filament.
 *
 * @return list<string>
 */
function menuViewClasses(string $view): array
{
    $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents(view()->getFinder()->find($view)));

    preg_match_all('/(?<![\w:-])class="([^"]*)"/', $source, $attributes);
    preg_match_all('/@class\(\[(.*?)\]\)/s', $source, $arrays);
    // A quoted value a condition compares with is not a class name.
    $conditions = (string) preg_replace('/[!=]==?\s*\'[^\']*\'/', '', implode(' ', $arrays[1]));
    preg_match_all('/\'([^\'$]*)\'/', $conditions, $quoted);

    $written = implode(' ', [...$attributes[1], ...$quoted[1]]);
    $written = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', ' ', $written);

    return array_values(array_unique(array_filter(
        explode(' ', (string) preg_replace('/\s+/', ' ', $written)),
        fn (string $class): bool => $class !== '' && ! str_starts_with($class, 'fi-'),
    )));
}

/** @return list<string> The words of a row's menu, as they are read. */
function menuMoreWords(HTMLDocument $document, int $row): array
{
    $words = [];

    foreach ($document->querySelectorAll('.fi-adjacency-list-item')->item($row)?->querySelectorAll('.capell-menu-more .fi-dropdown-list-item') ?? [] as $item) {
        $words[] = trim((string) preg_replace('/\s+/', ' ', (string) $item->textContent));
    }

    return $words;
}

it('shows a name, its address under it, Edit and one menu on each row', function (): void {
    $row = menuItemListDocument($this->menu)->querySelector('.fi-adjacency-list-item');
    assert($row instanceof Element);

    expect(trim((string) $row->querySelector('.capell-menu-label')?->textContent))->toBe('First')
        ->and(trim((string) $row->querySelector('.capell-menu-address')?->textContent))->toBe('Link: https://example.com')
        ->and($row->querySelector('.capell-menu-name')?->getAttribute('title'))->toBe('First, Link: https://example.com')
        ->and($row->querySelectorAll('.capell-menu-actions > button, .capell-menu-actions > a')->length)->toBe(1)
        ->and($row->querySelector('.capell-menu-actions > button')?->getAttribute('aria-label'))->toBe('Edit First')
        ->and(trim((string) $row->querySelector('.capell-menu-actions > button')?->textContent))->toBe('Edit')
        ->and($row->querySelector('.capell-menu-more button')?->getAttribute('aria-label'))->toBe('More actions for First');
});

it('puts only what can be done with a row into its menu, in words and in order', function (): void {
    $document = menuItemListDocument($this->menu);

    expect(menuMoreWords($document, 0))->toBe(['Add a sub-item', 'Move down', 'Remove'])
        ->and(menuMoreWords($document, 1))->toBe(['Add a sub-item', 'Move up', 'Make it a sub-item', 'Remove']);
});

it('gives the menu room for its words, German among them', function (): void {
    $panel = menuItemListDocument($this->menu)->querySelector('.capell-menu-more .fi-dropdown-panel');

    expect($panel?->getAttribute('class'))->toContain('fi-width-xs');
});

it('keeps Save the only button in the colour of the panel', function (): void {
    $document = menuItemListDocument($this->menu);

    foreach ($document->querySelectorAll('button') as $button) {
        if (str_contains($button->getAttribute('wire:click') ?? '', "mountAction('add'")
            || str_contains($button->getAttribute('wire:click') ?? '', "mountAction('check_saved_items'")) {
            expect($button->getAttribute('class'))->not->toContain('fi-color-primary');
        }
    }
});

it('opens an item when its name is clicked, and offers no link away from the editor', function (): void {
    $document = menuItemListDocument($this->menu);
    $name = $document->querySelector('.capell-menu-name');

    expect($name?->tagName)->toBe('BUTTON')
        ->and($name?->getAttribute('wire:click'))->toContain("mountAction('edit'")
        ->and($document->querySelectorAll('.fi-adjacency-list-item a[href]')->length)->toBe(0);
});

/* Alpine leaves what is under x-ignore alone, so rows drawn after an add, a move or a save had dead buttons. */
it('keeps the rows drawn later alive, by not telling Alpine to ignore the list', function (): void {
    $tree = menuItemListDocument($this->menu)->querySelector('.fi-adjacency-list-tree');

    expect($tree)->toBeInstanceOf(Element::class)
        ->and($tree?->hasAttribute('x-ignore'))->toBeFalse();
});

it('asks before unsaved changes are left, also where the panel does not ask for every page', function (): void {
    Filament::getCurrentOrDefaultPanel()?->unsavedChangesAlerts(false);

    $component = livewire(EditNavigation::class, ['record' => $this->menu->getRouteKey()]);

    expect($component->get('savedDataHash'))->toBeString()->not->toBeEmpty();
});

it('leaves the drag handle out of the Tab order, because the move buttons do its work', function (): void {
    expect(menuItemListDocument($this->menu)->querySelector('.capell-menu-handle button')?->getAttribute('tabindex'))->toBe('-1');
});

it('renames, nests and removes an item through the buttons, and stores it on save', function (): void {
    $component = livewire(EditNavigation::class, ['record' => $this->menu->getRouteKey()]);
    $row = fn (string $action, string $path, string $key): TestAction => TestAction::make($action)
        ->schemaComponent('items', schema: 'form')
        ->arguments(['statePath' => $path, 'cachedRecordKey' => $key]);

    $component->callAction($row('edit', 'data.items.' . $this->first, $this->first), ['label' => 'Renamed'])
        ->callAction($row('indent', 'data.items.' . $this->second, $this->second))
        ->call('save')
        ->assertHasNoFormErrors();

    $items = $this->menu->refresh()->items;

    expect($items[$this->first]->label)->toBe('Renamed')
        ->and($items[$this->first]->children->toCollection()->has($this->second))->toBeTrue();

    livewire(EditNavigation::class, ['record' => $this->menu->getRouteKey()])
        ->callAction($row('delete', 'data.items.' . $this->first . '.children.' . $this->second, $this->second))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->menu->refresh()->items[$this->first]->children->toCollection())->toBeEmpty();
});

it('offers a copy a free name and key, so that it can be saved as offered', function (string $page): void {
    Navigation::factory()->create(['name' => 'Main (2)', 'key' => 'main-2', 'site_id' => $this->menu->site_id]);
    $action = $page === EditNavigation::class
        ? TestAction::make('replicate')
        : TestAction::make('replicate')->table($this->menu);
    $parameters = $page === EditNavigation::class ? ['record' => $this->menu->getRouteKey()] : [];

    livewire($page, $parameters)
        ->mountAction($action)
        ->assertSchemaStateSet(['name' => 'Main (3)', 'key' => 'main-3'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $copy = Navigation::query()->where('key', 'main-3')->sole();

    expect($copy->name)->toBe('Main (3)')
        ->and($copy->items)->toHaveCount(2)
        ->and($this->menu->refresh()->only(['name', 'key']))->toBe(['name' => 'Main', 'key' => 'main']);
})->with(['the editor' => EditNavigation::class, 'the list' => ListNavigations::class]);

it('publishes a stylesheet of its own that styles the list', function (): void {
    expect(collect(FilamentAsset::getStyles(['capell-app/navigation']))->map->getId())->toContain('menu-items');
});

// Outcome: every part of the menu list that asks for a style gets one on screen, so no button is left hidden
/** @return list<string> */
function unstyledMenuClasses(string $view): array
{
    $own = dirname(__DIR__, 3) . '/resources/css/menu-items.css';
    $stylesheets = (is_file($own) ? file_get_contents($own) : '')
        . file_get_contents(dirname(__DIR__, 5) . '/vendor/capell-app/admin/publishes/styles/admin-theme.css');

    return array_values(array_filter(
        menuViewClasses($view),
        fn (string $class): bool => preg_match('/\\.' . preg_quote(addcslashes($class, ':/[].%!()'), '/') . '(?![\w-])/', $stylesheets) !== 1,
    ));
}

/*
 * The finished admin stylesheet is built ahead of time, so a class that only a view of this package, or of a
 * package whose view it shows, mentions does nothing. That is how the row buttons stayed hidden for good.
 */
it('styles every class of the list of menu items, whichever view draws it', function (): void {
    $editor = livewire(EditNavigation::class, ['record' => $this->menu->getRouteKey()])->instance();
    assert($editor instanceof EditNavigation);

    $list = array_find(
        $editor->getSchema('form')?->getFlatComponents(withHidden: true) ?? [],
        fn (object $component): bool => $component instanceof AdjacencyList,
    );
    assert($list instanceof AdjacencyList);

    expect(unstyledMenuClasses($list->getView()))->toBe([]);
});

it('styles every class of its other admin views', function (string $view): void {
    expect(unstyledMenuClasses($view))->toBe([]);
})->with([
    'capell-navigation::filament.forms.saved-items-check',
    'capell-navigation::filament.forms.navigation-impact-preview',
]);

it('notices when the view this list follows changes', function (): void {
    $vendorView = dirname(__DIR__, 5) . '/vendor/saade/filament-adjacency-list/resources/views/builder.blade.php';

    expect(hash_file('sha256', $vendorView))->toBe('86dab45e929f57b419cf7ed714560b8fead56478cf1ca50d8279227a620c9288');
});
