<?php

declare(strict_types=1);

use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Capell\Navigation\Actions\ApplyNavigationSiteSpecAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Creator\NavigationCreator;
use Capell\Tests\Fixtures\Models\User;

it('registers the navigation SiteSpec applier through the stable core tag', function (): void {
    expect(resolve(SiteSpecApplierRegistry::class)->keys())->toContain('navigation')
        ->and(app()->tagged(SiteSpecApplier::TAG))
        ->toContainEqual(resolve(ApplyNavigationSiteSpecAction::class));
});

it('applies ordered page references and replaces the same site navigation idempotently', function (): void {
    $language = Language::factory()->create(['code' => 'en']);
    $site = Site::factory()->language($language)->withTranslations()->create();
    $home = Page::factory()->site($site)->withTranslations(collect([$language]))->create(['name' => 'Home']);
    $about = Page::factory()->site($site)->withTranslations(collect([$language]))->create(['name' => 'About']);
    $spec = CapellSiteSpecData::from([
        'site' => ['name' => 'Harbour Books'],
        'theme' => ['key' => 'default'],
        'pages' => [],
        'navigations' => [[
            'key' => 'main',
            'name' => 'Primary navigation',
            'pageSlugs' => ['about', 'home'],
        ]],
    ]);

    $pagesBySlug = ['home' => $home, 'about' => $about];

    ApplyNavigationSiteSpecAction::run($spec, $site, $pagesBySlug);
    ApplyNavigationSiteSpecAction::run($spec, $site, $pagesBySlug);

    $navigation = Navigation::query()
        ->whereBelongsTo($site)
        ->whereBelongsTo($language)
        ->where('key', 'main')
        ->sole();
    $items = collect($navigation->items)->values();

    expect(Navigation::query()->whereBelongsTo($site)->where('key', 'main')->count())->toBe(1)
        ->and($navigation->name)->toBe('Primary navigation')
        ->and($items)->toHaveCount(2)
        ->and($items->pluck('type')->all())->toBe([
            NavigationItemType::Page->value,
            NavigationItemType::Page->value,
        ])
        ->and($items->pluck('data.pageable_id')->all())->toBe([$about->getKey(), $home->getKey()])
        ->and($items->pluck('data.pageable_type')->all())->toBe([$about->getMorphClass(), $home->getMorphClass()]);
});

it('keeps a menu somebody changed or removed since a SiteSpec wrote it, and updates one nobody touched', function (string $change, string $name): void {
    $language = Language::factory()->create(['code' => 'en']);
    $site = Site::factory()->language($language)->withTranslations()->create();
    $about = Page::factory()->site($site)->withTranslations(collect([$language]))->create(['name' => 'About']);
    $spec = static fn (string $name): CapellSiteSpecData => CapellSiteSpecData::from([
        'site' => ['name' => 'Harbour Books'],
        'theme' => ['key' => 'default'],
        'pages' => [],
        'navigations' => [['key' => 'main', 'name' => $name, 'pageSlugs' => ['about']]],
    ]);
    ApplyNavigationSiteSpecAction::run($spec('First'), $site, ['about' => $about]);
    $menu = Navigation::query()->whereBelongsTo($site)->where('key', 'main')->sole();

    match ($change) {
        'changed' => $menu->update(['name' => 'Our menu']),
        'removed' => $menu->delete(),
        default => null,
    };

    ApplyNavigationSiteSpecAction::run($spec('Second'), $site, ['about' => $about]);

    expect((string) Navigation::query()->whereBelongsTo($site)->where('key', 'main')->first()?->name)->toBe($name);
})->with([
    'changed' => ['changed', 'Our menu'],
    'removed' => ['removed', ''],
    'untouched' => ['untouched', 'Second'],
]);

it('leaves a menu somebody has saved alone, unless a public import is told to write over it', function (string $visibility, bool $saved, bool $replaced, bool $overChanges = false): void {
    $language = Language::factory()->create(['code' => 'en']);
    $site = Site::factory()->language($language)->withTranslations()->create();
    $about = Page::factory()->site($site)->withTranslations(collect([$language]))->create(['name' => 'About']);
    $menu = resolve(NavigationCreator::class)->footerNavigation(site: $site, language: $language, key: 'main');
    $menu->forceFill(['name' => 'Our menu', 'updated_by' => $saved ? User::factory()->create()->getKey() : null])->saveQuietly();
    $spec = CapellSiteSpecData::from([
        'site' => ['name' => 'Harbour Books'],
        'theme' => ['key' => 'default'],
        'pages' => [],
        'initialVisibility' => $visibility,
        'navigations' => [['key' => 'main', 'name' => 'Primary navigation', 'pageSlugs' => ['about']]],
    ]);

    $apply = static fn () => ApplyNavigationSiteSpecAction::run($spec, $site, ['about' => $about]);
    $overChanges ? SiteSpecWrites::overChanges($apply) : $apply();

    expect($menu->refresh()->name)->toBe($replaced ? 'Primary navigation' : 'Our menu')
        ->and($menu->items)->toHaveCount($replaced ? 1 : 0);
})->with([
    'a saved menu, drafts' => ['private', true, false],
    'the menu the install made, drafts' => ['private', false, true],
    'a saved menu, a public import' => ['public', true, false],
    'a saved menu, a public import that writes over changes' => ['public', true, true, true],
    'a saved menu, drafts that write over changes' => ['private', true, false, true],
]);
