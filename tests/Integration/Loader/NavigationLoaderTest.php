<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Enums\NavigationHandle;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Loader\NavigationLoader;

it('finds no menu for a site that has none', function (): void {
    $site = Site::factory()->withTranslations()->create();
    Page::factory()->site($site)->home()->withTranslations(slug: '/')->create();

    $nav = NavigationLoader::getNavigation(NavigationHandle::Main, $site, $site->language, true);

    expect($nav)->toBeNull();
});

it('falls back to current site navigation before global navigation', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    Page::factory()->site($site)->home()->withTranslations(slug: '/')->create();

    $globalNavigation = Navigation::factory()->create([
        'key' => NavigationHandle::Main->value,
        'site_id' => null,
        'language_id' => null,
        'name' => 'Global Main',
    ]);

    $siteNavigation = Navigation::factory()->create([
        'key' => NavigationHandle::Main->value,
        'site_id' => $site->getKey(),
        'language_id' => null,
        'name' => 'Site Main',
    ]);

    Navigation::factory()->create([
        'key' => NavigationHandle::Main->value,
        'site_id' => $otherSite->getKey(),
        'language_id' => null,
        'name' => 'Other Site Main',
    ]);

    $navigation = NavigationLoader::getNavigation(NavigationHandle::Main, $site, $site->language, true);

    expect($navigation?->getKey())->toBe($siteNavigation->getKey())
        ->and($navigation?->getKey())->not()->toBe($globalNavigation->getKey());
});

it('does not load pending or expired navigations by key or id', function (): void {
    $site = Site::factory()->withTranslations()->create();
    Page::factory()->site($site)->home()->withTranslations(slug: '/')->create();

    $pendingNavigation = Navigation::factory()->create([
        'key' => 'seasonal',
        'site_id' => $site->getKey(),
        'language_id' => $site->language->getKey(),
        'visible_from' => now()->addDay(),
    ]);

    $expiredNavigation = Navigation::factory()->create([
        'key' => 'archive',
        'site_id' => $site->getKey(),
        'language_id' => $site->language->getKey(),
        'visible_until' => now()->subDay(),
    ]);

    $publishedNavigation = Navigation::factory()->create([
        'key' => 'published',
        'site_id' => $site->getKey(),
        'language_id' => $site->language->getKey(),
    ]);

    expect(NavigationLoader::getNavigation('seasonal', $site, $site->language, true))->toBeNull()
        ->and(NavigationLoader::getNavigation('archive', $site, $site->language, true))->toBeNull()
        ->and(NavigationLoader::getNavigationById((int) $pendingNavigation->getKey(), $site, $site->language))->toBeNull()
        ->and(NavigationLoader::getNavigationById((int) $expiredNavigation->getKey(), $site, $site->language))->toBeNull()
        ->and(NavigationLoader::getNavigationById((int) $publishedNavigation->getKey(), $site, $site->language)?->getKey())->toBe($publishedNavigation->getKey());
});

it('does not load another site navigation by raw id', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();

    $otherNavigation = Navigation::factory()->create([
        'key' => 'footer',
        'site_id' => $otherSite->getKey(),
        'language_id' => $otherSite->language->getKey(),
        'name' => 'Other Site Footer',
    ]);

    $globalNavigation = Navigation::factory()->create([
        'key' => 'global',
        'site_id' => null,
        'language_id' => null,
        'name' => 'Global Navigation',
    ]);

    expect(NavigationLoader::getNavigationById((int) $otherNavigation->getKey(), $site, $site->language))->toBeNull()
        ->and(NavigationLoader::getNavigationById((int) $globalNavigation->getKey(), $site, $site->language)?->getKey())->toBe($globalNavigation->getKey());
});
