<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Core\Models\Language;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('navigation');

/**
 * The menus list kit tiles as a person sees them: label => [count, link query].
 *
 * @return array<string, array{count: string, query: array<int|string, mixed>}>
 */
function navigationListKitTiles(): array
{
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => ListNavigations::getResource()])->html();
    preg_match_all(
        '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );
    $tiles = [];

    foreach ($matches as $match) {
        preg_match('/href="([^"]*)"/', $match[1], $href);
        parse_str((string) parse_url(html_entity_decode($href[1] ?? ''), PHP_URL_QUERY), $query);
        $tiles[html_entity_decode($match[2])] = ['count' => html_entity_decode($match[3]), 'query' => $query];
    }

    return $tiles;
}

beforeEach(function (): void {
    Language::factory()->default()->create();
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
});

it('counts live, not live and empty menus on the tiles', function (): void {
    Navigation::factory()->create(['items' => [['label' => 'Home', 'type' => 'external_link', 'data' => ['url' => 'https://example.com'], 'children' => []]]]);
    Navigation::factory()->create(['items' => [['label' => 'Home', 'type' => 'external_link', 'data' => ['url' => 'https://example.com'], 'children' => []]], 'visible_until' => now()->subDay()]);
    Navigation::factory()->create();

    expect(array_map(static fn (array $tile): string => $tile['count'], navigationListKitTiles()))->toBe([
        __('capell-navigation::navigation.list_kit.total') => '3',
        __('capell-navigation::navigation.list_kit.live') => '2',
        __('capell-navigation::navigation.list_kit.not_live') => '1',
        __('capell-navigation::navigation.list_kit.empty') => '1',
    ]);
});

it('opens the menus list showing only empty menus when the Empty tile is followed', function (): void {
    $filled = Navigation::factory()->create(['items' => [['label' => 'Home', 'type' => 'external_link', 'data' => ['url' => 'https://example.com'], 'children' => []]]]);
    $empty = Navigation::factory()->create();
    $query = navigationListKitTiles()[__('capell-navigation::navigation.list_kit.empty')]['query'];

    Livewire::withQueryParams($query)
        ->test(ListNavigations::class)
        ->assertCanSeeTableRecords([$empty])
        ->assertCanNotSeeTableRecords([$filled]);
});

it('opens the menus list showing only menus that are not live when the Not live tile is followed', function (): void {
    $live = Navigation::factory()->create();
    $expired = Navigation::factory()->create(['visible_until' => now()->subDay()]);
    $query = navigationListKitTiles()[__('capell-navigation::navigation.list_kit.not_live')]['query'];

    Livewire::withQueryParams($query)
        ->test(ListNavigations::class)
        ->assertCanSeeTableRecords([$expired])
        ->assertCanNotSeeTableRecords([$live]);
});
