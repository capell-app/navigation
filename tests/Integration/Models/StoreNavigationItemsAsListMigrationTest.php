<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Navigation\Models\Navigation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

uses()->group('navigation');

beforeEach(function (): void {
    Language::factory()->default()->create();
});

function storeNavigationItemsAsList(): void
{
    $migration = require __DIR__ . '/../../../database/migrations/2026_12_23_000010_store_navigation_items_as_a_list.php';
    assert($migration instanceof Migration && method_exists($migration, 'up'));
    $migration->up();
}

function storedNavigationItems(Navigation $navigation): string
{
    $items = DB::table('navigations')->where('id', $navigation->getKey())->value('items');

    return is_string($items) ? $items : '';
}

/** @return array<array-key, mixed> */
function decodedNavigationItems(string $json): array
{
    return (array) json_decode($json, true);
}

it('turns the items of every menu into lists in the order visitors see, keeps every item and can run twice', function (): void {
    $menu = Navigation::factory()->create(['items' => []]);
    $deleted = Navigation::factory()->create(['items' => []]);
    $empty = Navigation::factory()->create(['items' => []]);
    $none = Navigation::factory()->create(['items' => null]);
    $link = static fn (string $label, array $more = []): array => ['label' => $label, 'type' => 'link', 'data' => ['url' => '/' . $label, 'extra' => (object) []], ...$more];
    $old = (object) [
        'aa' => $link('One', ['children' => (object) ['cc' => $link('Child one'), 'dd' => $link('Child two', ['key' => 'aa'])]]),
        'bb' => $link('Two', ['key' => null, 'unknown' => 'kept', 'children' => []]),
        '12' => $link('Three', ['key' => 'own']),
    ];
    DB::table('navigations')->where('id', $menu->getKey())->update(['items' => json_encode($old), 'updated_at' => '2020-01-01 00:00:00']);
    DB::table('navigations')->where('id', $deleted->getKey())->update(['items' => json_encode((object) ['aa' => $link('Gone')]), 'deleted_at' => now()]);
    DB::table('navigations')->where('id', $empty->getKey())->update(['items' => '{}']);
    // What the database returns now is what visitors see now: MySQL has sorted these keys already.
    $before = array_column(decodedNavigationItems(storedNavigationItems($menu)), 'label');

    storeNavigationItemsAsList();
    $first = storedNavigationItems($menu);
    $items = decodedNavigationItems($first);
    $byLabel = array_column($items, null, 'label');

    expect($items)->toBeList()
        ->and(array_column($items, 'label'))->toBe($before)
        ->and(data_get($byLabel, 'One.key'))->toBe('aa')
        ->and(data_get($byLabel, 'One.children'))->toBeList()
        ->and(array_column((array) data_get($byLabel, 'One.children'), 'label'))->toBe(['Child one', 'Child two'])
        // A key used twice names one item only.
        ->and(array_column((array) data_get($byLabel, 'One.children'), 'key'))->toBe(['cc', 'dd'])
        ->and(data_get($byLabel, 'Two'))->toMatchArray(['key' => 'bb', 'unknown' => 'kept', 'children' => []])
        ->and(data_get($byLabel, 'Three.key'))->toBe('own')
        ->and(data_get(json_decode($first), '0.data.extra'))->toBeInstanceOf(stdClass::class)
        ->and(data_get(decodedNavigationItems(storedNavigationItems($deleted)), '0'))->toMatchArray(['label' => 'Gone', 'key' => 'aa'])
        ->and(storedNavigationItems($empty))->toBe('[]')
        ->and(DB::table('navigations')->where('id', $none->getKey())->value('items'))->toBeNull()
        ->and($menu->refresh()->updated_at?->toDateString())->toBe('2020-01-01');

    storeNavigationItemsAsList();

    expect(storedNavigationItems($menu))->toBe($first);
});
