<?php

declare(strict_types=1);

use Capell\Core\Events\SiteReplicated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Providers\NavigationServiceProvider;

it('copies no navigations to a replicated site while Navigation is disabled, and copies once re-enabled', function (): void {
    $source = Site::factory()->create();
    $replica = Site::factory()->create();
    Navigation::factory()->create(['site_id' => $source->getKey(), 'key' => 'main', 'name' => 'Main menu']);
    $copied = static fn (): array => Navigation::query()->where('site_id', $replica->getKey())->pluck('name')->all();

    CapellCore::markPackageDisabled(NavigationServiceProvider::$packageName);
    event(new SiteReplicated($source, $replica, ['copy_navigations' => true]));

    expect($copied())->toBe([]);

    CapellCore::markPackageInstalled(NavigationServiceProvider::$packageName);
    event(new SiteReplicated($source, $replica, ['copy_navigations' => true]));

    expect($copied())->toBe(['Main menu']);
});
