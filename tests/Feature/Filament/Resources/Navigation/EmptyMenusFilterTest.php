<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

it('counts as empty only the menus with no items, whether they are saved as a list or an object', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->create();
    $item = ['type' => 'page', 'data' => ['pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()], 'children' => []];
    $menu = fn (mixed $items): Navigation => Navigation::factory()->site($site)->create(['items' => $items]);

    $empty = [$menu([])->getKey(), $menu(null)->getKey()];
    $menu([$item]);
    $menu(['b4a1c0de' => $item]);

    expect(NavigationResource::whereEmpty(NavigationResource::getEloquentQuery())->orderBy('id')->pluck('id')->all())->toBe($empty);
});

it('asks PostgreSQL for no JSON length, which it refuses for an object', function (): void {
    // Compiles only: nothing connects to a server.
    config()->set('database.connections.pgsql_grammar', ['driver' => 'pgsql', 'database' => 'unused', 'prefix' => '']);

    $sql = NavigationResource::whereEmpty(NavigationResource::getEloquentQuery()->getModel()->on('pgsql_grammar'))->toSql();

    expect($sql)->not->toContain('array_length')->toContain('::text');
});
