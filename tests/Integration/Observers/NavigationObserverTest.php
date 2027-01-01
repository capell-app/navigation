<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Navigation\Contracts\NavigationNamesResolver;
use Capell\Navigation\Models\Navigation;

it('offers the new name of a renamed menu straight away', function (): void {
    [$navigation, $names] = navigationObserverMenu();

    expect($names())->toBe([$navigation->id => 'Main menu']);

    $navigation->update(['name' => 'Shop menu']);

    expect($names())->toBe([$navigation->id => 'Shop menu']);
});

it('stops offering a deleted menu straight away', function (): void {
    [$navigation, $names] = navigationObserverMenu();

    expect($names())->toBe([$navigation->id => 'Main menu']);

    $navigation->delete();

    expect($names())->toBe([]);
});

/**
 * @return array{Navigation, Closure(): array<int, string>}
 */
function navigationObserverMenu(): array
{
    $language = Language::factory()->create();
    $site = Site::factory()->create();
    $navigation = Navigation::factory()->create([
        'name' => 'Main menu',
        'site_id' => $site->getKey(),
        'language_id' => $language->getKey(),
    ]);

    return [
        $navigation,
        static fn (): array => resolve(NavigationNamesResolver::class)->resolve((int) $site->getKey(), [(int) $language->getKey()]),
    ];
}
