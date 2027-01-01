<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\MovePageInNavigationAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\DataCollection;

uses(CreatesAdminUser::class)->group('navigation');

it('never puts an item into a submenu that fills itself, whatever place is asked for', function (string $place): void {
    $items = [
        'home' => ['label' => 'Home', 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/'], 'children' => []],
        'services' => ['label' => null, 'type' => NavigationItemType::Page->value, 'data' => ['pageable_id' => 1, 'pageable_type' => 'page', 'auto_children' => true], 'children' => []],
    ];

    $placed = NavigationPlaces::insert($items, $place, 'mine', ['label' => 'Mine', 'children' => []]);

    // One item inside would hide every sub-page the submenu lists by itself.
    expect(data_get($placed, 'items.services.children'))->toBe([])
        ->and(array_keys($placed['items']))->toBe(['home', 'services', 'mine'])
        ->and($placed['found'])->toBeFalse();
})->with(['inside it' => ['inside:services'], 'after an item that has left it' => ['after:services/gone']]);

it('keeps what stands under a moved page from people who could not see it before', function (string $place, mixed $audience): void {
    test()->actingAsAdmin();
    $actor = auth()->user();
    assert($actor instanceof Authenticatable);
    $site = Site::factory()->withTranslations()->createOne();
    $page = Page::factory()->site($site)->withTranslations()->createOne();
    $link = static fn (string $label, array $data = [], array $children = []): array => ['label' => $label, 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/x', ...$data], 'children' => $children];
    $own = [
        'label' => null,
        'type' => NavigationItemType::Page->value,
        'data' => ['site_id' => $site->id, 'pageable_id' => $page->id, 'pageable_type' => $page->getMorphClass()],
        'children' => ['prices' => $link('Prices')],
    ];
    $menu = Navigation::factory()->site($site)->create(['items' => [
        'members' => $link('Members', ['visibility' => 'authenticated'], ['own' => $own, 'offers' => $link('Offers')]),
    ]]);

    MovePageInNavigationAction::run($page, $menu, $place, $actor);

    $stored = $menu->refresh()->items;
    $items = $stored instanceof DataCollection ? $stored->toArray() : (array) $stored;
    $moved = NavigationPlaces::take($items, 'own')['item'];

    expect(data_get($moved, 'children.prices.data.visibility'))->toBe($audience)
        ->and(data_get($moved, 'children.prices.is_visible'))->toBeTrue()
        ->and(data_get($moved, 'data.visibility'))->toBeNull();
})->with(['out of the submenu' => ['end', 'authenticated'], 'inside the same submenu' => ['after:members/offers', null]]);

it('keeps the limit of every submenu a page leaves, also in an older menu whose items are only numbered', function (): void {
    test()->actingAsAdmin();
    $actor = auth()->user();
    assert($actor instanceof Authenticatable);
    $site = Site::factory()->withTranslations()->createOne();
    $page = Page::factory()->site($site)->withTranslations()->createOne();
    $link = static fn (string $label, array $data = [], array $children = []): array => ['label' => $label, 'type' => NavigationItemType::Link->value, 'data' => ['url' => '/' . $label, ...$data], 'children' => $children];
    $own = [
        'label' => null,
        'type' => NavigationItemType::Page->value,
        'data' => ['site_id' => $site->id, 'pageable_id' => $page->id, 'pageable_type' => $page->getMorphClass()],
        'children' => [$link('Prices'), $link('Staff', ['visibility' => 'role', 'role' => 'staff'])],
    ];
    $menu = Navigation::factory()->site($site)->create(['items' => []]);
    // As an older version stored it: no item has a key.
    DB::table($menu->getTable())->where('id', $menu->id)->update(['items' => json_encode([
        $link('Home'),
        $link('Members', ['visibility' => 'authenticated'], [$link('Inner', [], [$own])]),
    ], JSON_THROW_ON_ERROR)]);

    MovePageInNavigationAction::run($page, Navigation::query()->whereKey($menu->id)->firstOrFail(), 'end', $actor);

    $stored = Navigation::query()->whereKey($menu->id)->firstOrFail()->items;
    $items = $stored instanceof DataCollection ? $stored->toArray() : (array) $stored;
    $moved = collect($items)->firstWhere('type', NavigationItemType::Page->value);

    expect($items)->toHaveCount(3)
        ->and(data_get($moved, 'children.*.label'))->toBe(['Prices', 'Staff'])
        ->and(data_get($moved, 'children.*.data.visibility'))->toBe(['authenticated', 'role'])
        // An item holds one limit only, so the one with another is hidden.
        ->and(data_get($moved, 'children.*.is_visible'))->toBe([true, false]);
});
