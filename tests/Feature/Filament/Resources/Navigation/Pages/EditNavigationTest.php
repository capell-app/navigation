<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Actions\BuildNavigationRenderModelAction;
use Capell\Navigation\Actions\CheckSavedNavigationItemsAction;
use Capell\Navigation\Data\NavigationItemAvailabilityData;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Enums\NavigationPurpose;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Registry\NavigationHandleRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\HTMLDocument;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

use function Pest\Laravel\assertSoftDeleted;
use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    Language::factory()->default()->create();

    test()->actingAsAdmin();
});

it('can retrieve data', function (): void {
    $navigation = Navigation::factory()->create();

    livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaStateSet([
            'name' => $navigation->name,
            'key' => $navigation->key,
        ]);
});

it('offers a copy of a footer menu as a custom menu with its own key', function (): void {
    $navigation = Navigation::factory()->create([
        'key' => 'footer',
        'name' => 'Footer navigation',
    ]);

    $component = livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->mountAction('replicate');

    // "footer-2" is not the footer's key, so the window must not say it is the footer menu.
    $component->assertFormSet(['purpose' => NavigationPurpose::Custom], 'mountedActionSchema0');

    expect($component->get('mountedActions.0.data.key'))->toBe('footer-2');

    $component
        ->assertFormFieldVisible('key', 'mountedActionSchema0')
        ->fillForm([
            'name' => 'Footer navigation copy',
            'key' => 'footer-copy',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Navigation::query()->where('key', 'footer-copy')->exists())->toBeTrue();
});

it('shows a registered custom key when replicating a custom navigation', function (): void {
    NavigationHandleRegistry::register('account-menu', 'Account menu');

    try {
        $navigation = Navigation::factory()->create([
            'key' => 'account-menu',
            'name' => 'Account menu',
        ]);

        $component = livewire(EditNavigation::class, [
            'record' => $navigation->getRouteKey(),
        ])
            ->assertSuccessful()
            ->mountAction('replicate');

        $component->assertFormSet(['purpose' => NavigationPurpose::Custom], 'mountedActionSchema0');

        expect($component->get('mountedActions.0.data.key'))->toBe('account-menu-2');

        $component
            ->assertFormFieldVisible('key', 'mountedActionSchema0')
            ->fillForm([
                'name' => 'Account menu copy',
                'key' => 'account-menu-copy',
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect(Navigation::query()->where('key', 'account-menu-copy')->exists())->toBeTrue();
    } finally {
        NavigationHandleRegistry::flush();
    }
});

it('preserves a registered custom key through an edit save', function (): void {
    NavigationHandleRegistry::register('account-menu', 'Account menu');

    try {
        $navigation = Navigation::factory()->create([
            'key' => 'account-menu',
            'name' => 'Account menu',
        ]);

        livewire(EditNavigation::class, [
            'record' => $navigation->getRouteKey(),
        ])
            ->assertSuccessful()
            ->assertSchemaStateSet(['key' => 'account-menu'])
            ->fillForm(['name' => 'Account navigation'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($navigation->refresh())
            ->key->toBe('account-menu')
            ->name->toBe('Account navigation');
    } finally {
        NavigationHandleRegistry::flush();
    }
});

it('says in one line how many pages show the menu, and lists them when it is opened', function (): void {
    $language = Language::query()->firstOrFail();
    $site = Site::factory()->language($language)->withTranslations(siteDomainData: [
        'domain' => 'example.test',
        'scheme' => 'http',
        'path' => null,
    ])->create();
    $page = Page::factory()->site($site)->withTranslations($language)->create(['name' => 'Home']);

    PageUrl::factory()->page($page)->site($site)->language($language)->create(['url' => '/home']);

    $navigation = Navigation::factory()->site($site)->language($language)->create();

    $html = livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->html();

    $listed = array_map(static fn (string $text): string => preg_quote(e($text), '/'), [
        'Home',
        'http://example.test/home',
        __('capell-navigation::generic.impact_preview_cache'),
        __('capell-navigation::generic.impact_preview_reversibility'),
    ]);

    expect($html)->toMatch('/<details>\s*<summary[^>]*>\s*Shown on 1 page\s*<\/summary>.*' . implode('.*', $listed) . '.*<\/details>/s');
});

it('keeps Delete in the More menu, last, instead of as a red button at the top', function (): void {
    $navigation = Navigation::factory()->create();

    $page = livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])->instance();
    assert($page instanceof EditNavigation);
    $header = $page->getCachedHeaderActions();

    expect($header)->toHaveCount(1);

    $more = $header[0];
    assert($more instanceof ActionGroup);
    // Delete stands apart, below a line of its own.
    $last = array_last($more->getActions());
    $last = $last instanceof ActionGroup ? array_last($last->getActions()) : $last;
    assert($last instanceof Action);

    expect($more->getLabel())->toBe(__('capell-admin::button.more'))
        ->and($last->getName())->toBe('delete');
});

it('can save', function (): void {
    $navigation = Navigation::factory()->create();
    $newData = Navigation::factory()->make();

    livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => $newData->name,
            'key' => $newData->key,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($navigation->refresh())
        ->name->toBe($newData->name)
        ->key->toBe($newData->key);
});

test('validates edit navigation', function (): void {
    $navigation = Navigation::factory()->create();

    livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => null,
            'key' => null,
        ])
        ->call('save')
        ->assertHasFormErrors([
            'name' => 'required',
            'key' => 'required',
        ]);
});

it('can delete', function (): void {
    $navigation = Navigation::factory()->create();

    livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction('delete')
        ->assertHasNoFormErrors();

    assertSoftDeleted($navigation, ['id' => $navigation->id]);
});

it('can edit items with link', function (): void {
    $uuid = (string) Str::uuid();
    $linkType = NavigationItemType::Link;
    $data = ['url' => 'https://example.com'];

    $navigation = Navigation::factory()
        ->items([
            $uuid => [
                'type' => $linkType,
                'label' => 'Initial Label',
                'data' => $data,
            ],
        ])
        ->create();

    livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->mountAction(
            TestAction::make('edit')
                ->schemaComponent('items', schema: 'form')
                ->arguments(['cachedRecordKey' => $uuid, 'statePath' => 'data.items.' . $uuid]),
        )
        ->fillForm([
            'label' => 'Test',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect($navigation->refresh())->items->toHaveCount(1)
        ->and($navigation->items[$uuid])
        ->label->toBe('Test')
        ->type->toBe($linkType);
});

it('can edit items with page', function (): void {
    $uuid = (string) Str::uuid();
    $linkType = NavigationItemType::Page;
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $data = ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()];

    $navigation = Navigation::factory()
        ->site($site)
        // A random language the site does not have would fail the form's language check.
        ->language($site->language)
        ->items([
            $uuid => [
                'type' => $linkType,
                'label' => 'Initial Label',
                'data' => $data,
            ],
        ])
        ->create();

    livewire(EditNavigation::class, [
        'record' => $navigation->getRouteKey(),
    ])
        ->assertSuccessful()
        ->mountAction(
            TestAction::make('edit')
                ->schemaComponent('items', schema: 'form')
                ->arguments(['cachedRecordKey' => $uuid, 'statePath' => 'data.items.' . $uuid]),
        )
        ->fillForm([
            'label' => 'Test',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect($navigation->refresh())->items->toHaveCount(1)
        ->and($navigation->items[$uuid])
        ->label->toBe('Test')
        ->type->toBe($linkType)
        ->data->toMatchArray(['pageable_id' => $page->getKey(), 'site_id' => $site->getKey()]);
});

it('keeps the edited menu site when creating another menu', function (): void {
    Site::factory()->default()->withTranslations()->create();
    $site = Site::factory()->withTranslations()->create();
    $navigation = Navigation::factory()->site($site)->create();

    livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])
        ->mountAction('create')
        ->assertActionDataSet(['site_id' => $site->getKey()]);
});

it('checks saved targets on the real form and agrees with anonymous rendered navigation', function (): void {
    $language = Language::query()->firstOrFail();
    $site = Site::factory()->language($language)->withTranslations(siteDomainData: [
        'scheme' => 'https', 'domain' => 'menu.example.test', 'path' => null,
    ])->create();
    $currentPage = Page::factory()->site($site)->home()->withTranslations($language, slug: '/')->create();
    $ready = Page::factory()->site($site)->withTranslations($language, slug: '/ready')->create();
    $scheduled = Page::factory()->site($site)->withTranslations($language, slug: '/scheduled')->create([
        'visible_from' => now()->addDay(),
    ]);
    $disabled = Page::factory()->site($site)->withTranslations($language, slug: '/disabled')->create();
    $disabled->pageUrls()->update(['status' => false]);
    $otherSite = Site::factory()->language($language)->withTranslations()->create();
    $forbidden = Page::factory()->site($otherSite)->withTranslations($language)->create(['name' => 'Confidential target title']);
    $items = [];
    foreach ([$ready, $scheduled, $disabled, $forbidden] as $page) {
        $items[] = [
            'type' => NavigationItemType::Page->value,
            'label' => null,
            'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()],
        ];
    }

    $items[] = ['label' => 'Hidden item', 'type' => 'link', 'is_visible' => false, 'data' => ['url' => '/hidden']];
    $navigation = Navigation::factory()->site($site)->language($language)->create(['key' => 'availability-menu', 'items' => $items]);
    $action = TestAction::make('check_saved_items')->schemaComponent('savedItemActions');
    $component = livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])
        ->mountAction($action);
    $dom = HTMLDocument::createFromString($component->getMountedActionModalHtml(), LIBXML_NOERROR, 'UTF-8');
    expect($dom->querySelectorAll('[data-availability="ready"]')->length)->toBe(1)
        ->and($dom->querySelectorAll('[data-availability="not_published"]')->length)->toBe(1)
        ->and($dom->querySelectorAll('[data-availability="target_disabled"]')->length)->toBe(1)
        ->and($dom->querySelectorAll('[data-availability="unavailable"]')->length)->toBe(1)
        ->and($dom->querySelectorAll('[data-availability="hidden"]')->length)->toBe(1);
    $component->assertMountedActionModalSee(__('capell-navigation::generic.saved_items_scope'));
    $check = view('capell-navigation::filament.forms.saved-items-check', [
        'rows' => CheckSavedNavigationItemsAction::run($navigation),
    ])->render();
    expect($check)->not->toContain('Confidential target title')
        // Each item goes by its own label or its page's name; only a page out of reach is left with its place in the list.
        ->toContain(e($ready->name), e($scheduled->name), e($disabled->name), 'Hidden item', 'Item 4')
        ->not->toContain('Item 1<')
        ->not->toContain('Item 5<');

    auth()->logout();
    BuildNavigationRenderModelAction::flushPageCache();
    $domain = $site->siteDomains()->firstOrFail();
    $public = $this->blade(
        '<x-capell-navigation::menu key="availability-menu" :site="$site" :language="$language" :page="$currentPage" :domain="$domain" />',
        ['site' => $site, 'language' => $language, 'currentPage' => $currentPage, 'domain' => $domain],
    );
    $publicDom = HTMLDocument::createFromString((string) $public, LIBXML_NOERROR, 'UTF-8');
    expect($publicDom->querySelectorAll('nav a')->length)->toBe(1)
        ->and($publicDom->querySelector('nav a')?->getAttribute('href'))->toEndWith('/ready')
        ->and((string) $public)->not->toContain('data-availability')->not->toContain('Confidential target title')->not->toContain('Hidden item');

    $scheduled->update(['visible_from' => now()->subMinute()]);
    $disabled->pageUrls()->update(['status' => true]);
    test()->actingAsAdmin();
    $component->unmountAction()->mountAction($action);
    $refreshed = HTMLDocument::createFromString($component->getMountedActionModalHtml(), LIBXML_NOERROR, 'UTF-8');
    expect($refreshed->querySelectorAll('[data-availability="ready"]')->length)->toBe(3);
});

it('checks saved items without reading unsaved item changes', function (): void {
    $navigation = Navigation::factory()->create(['items' => [
        ['type' => 'link', 'label' => 'Saved link', 'data' => ['url' => '/saved']],
    ]]);
    $navigation->items = [];

    $rows = CheckSavedNavigationItemsAction::run($navigation);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->status)->toBe('ready');
});

it('denies saved item diagnostics to anonymous visitors', function (): void {
    $navigation = Navigation::factory()->create();
    auth()->logout();
    expect(fn () => CheckSavedNavigationItemsAction::run($navigation))
        ->toThrow(AuthorizationException::class);
});

it('explains nested omissions and anonymous audience conditions', function (): void {
    $navigation = Navigation::factory()->create(['items' => [
        ['type' => 'heading', 'label' => 'Hidden parent', 'is_visible' => false, 'children' => [
            ['type' => 'link', 'data' => ['url' => '/child']],
        ]],
        ['type' => 'link', 'data' => ['url' => '/members', 'visibility' => 'authenticated']],
        ['type' => 'link', 'data' => ['url' => '/guests', 'visibility' => 'guests']],
        ['type' => 'link', 'data' => ['url' => 'javascript:alert(1)']],
    ]]);
    $rows = CheckSavedNavigationItemsAction::run($navigation);
    expect(array_map(static fn (NavigationItemAvailabilityData $row): string => $row->status, $rows))
        ->toBe(['hidden', 'parent_omitted', 'audience', 'ready', 'invalid_url'])
        ->and($rows[1]->position)->toBe('1.1');
});

it('says that the menu changed after it was opened before it saves over the change, and keeps the work', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->create();
    $menu = Navigation::factory()->site($site)->create(['name' => 'Main menu', 'language_id' => null, 'items' => []]);
    $count = static fn (): int => count($menu->refresh()->items ?? []);

    $editor = livewire(EditNavigation::class, ['record' => $menu->getRouteKey()])->fillForm(['name' => 'My name']);

    AddPageToNavigationAction::run($page, $menu);

    $editor->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-navigation::navigation.changed_meanwhile.title'))
        ->assertSchemaStateSet(['name' => 'My name']);

    expect($count())->toBe(1)
        ->and($menu->name)->toBe('Main menu');

    // Told once, the person may still decide for their own version.
    $editor->call('save')->assertHasNoFormErrors();

    expect($count())->toBe(0)
        ->and($menu->name)->toBe('My name');

    // Their own save is no change made elsewhere.
    $editor->fillForm(['name' => 'My second name'])->call('save')->assertHasNoFormErrors();

    expect($menu->refresh()->name)->toBe('My second name');
});
