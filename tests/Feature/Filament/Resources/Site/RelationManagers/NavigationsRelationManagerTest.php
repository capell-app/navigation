<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Models\Site;
use Capell\Navigation\Filament\Resources\Sites\RelationManagers\NavigationsRelationManager;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class);

it('can list navigations', function (): void {
    test()->actingAsAdmin();

    $site = Site::factory()
        ->has(Navigation::factory()->count(10), 'navigations')
        ->create();

    $navigation = $site->navigations->first();

    livewire(NavigationsRelationManager::class, [
        'ownerRecord' => $site,
        'pageClass' => EditSite::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(10)
        ->assertCanSeeTableRecords($site->navigations)
        ->assertTableColumnStateSet('name', $navigation->name, record: $navigation);
});

it('can search navigations', function (): void {
    test()->actingAsAdmin();

    $site = Site::factory()
        ->has(Navigation::factory()->count(10), 'navigations')
        ->create();

    $navigation = $site->navigations->random();

    livewire(NavigationsRelationManager::class, [
        'ownerRecord' => $site,
        'pageClass' => EditSite::class,
    ])
        ->assertSuccessful()
        ->searchTable($navigation->name)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$navigation]);
});

it('says in plain words what the menus of a site are, in each language', function (string $locale, string $words): void {
    // Bug caught: the line read "Navigations which belong to this site".
    test()->actingAsAdmin();
    app()->setLocale($locale);

    livewire(NavigationsRelationManager::class, ['ownerRecord' => Site::factory()->create(), 'pageClass' => EditSite::class])
        ->assertSuccessful()
        ->assertSee($words);
})->with([
    'English' => ['en', 'These menus belong to this site.'],
    'German' => ['de', 'Diese Menüs gehören zu dieser Website.'],
]);
