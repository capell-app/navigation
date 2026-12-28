<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Navigation\Enums\NavigationCacheEnum;
use Capell\Navigation\Filament\Resources\Navigations\Pages\CreateNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function navigationCacheVersion(): mixed
{
    return Cache::get(NavigationCacheEnum::RenderModelsVersion->value);
}

it('clears the menus after a page is committed, and not for a page that is not saved', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $before = navigationCacheVersion();

    DB::beginTransaction();
    $page->update(['name' => 'Undone']);
    expect(navigationCacheVersion())->toBe($before);
    DB::rollBack();
    expect(navigationCacheVersion())->toBe($before);

    DB::transaction(static function () use ($page, $before): void {
        $page->refresh()->update(['name' => 'Saved']);
        expect(navigationCacheVersion())->toBe($before);
    });

    expect(navigationCacheVersion())->not->toBe($before);
});

it('clears the menus when Core finds a save whose clearing was lost', function (): void {
    $before = navigationCacheVersion();

    Event::dispatch('Capell\Core\Events\StoredCopiesOutdated');

    expect(navigationCacheVersion())->not->toBe($before);
});

it('saves a menu together with what belongs to it, or not at all', function (): void {
    expect(new CreateNavigation()->hasDatabaseTransactions())->toBeTrue()
        ->and(new EditNavigation()->hasDatabaseTransactions())->toBeTrue();
});
