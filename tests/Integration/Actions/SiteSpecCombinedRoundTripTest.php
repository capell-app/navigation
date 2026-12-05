<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildCapellSiteFromSpecAction;
use Capell\Core\Actions\ExportSiteSpecAction;
use Capell\Core\Actions\PlanSiteSpecAction;
use Capell\Core\Actions\Properties\SetPagePropertyValuesAction;
use Capell\Core\Data\Properties\PropertyValueData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecNavigationData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Export, import onto a new site and export again, with navigation, page properties and media together.
 * Each part has its own round-trip test; this catches parts that interfere once they share one spec, such
 * as an import order that writes navigation before the pages it links, or media that changes a page's plan.
 */
beforeEach(function (): void {
    Queue::fake();
    Storage::fake('public', ['url' => 'https://93.184.216.34/storage']);
    config()->set('media-library.disk_name', 'public');
    config()->set('media-library.queue_conversions_by_default', true);
    Http::fake(['https://93.184.216.34/*' => Http::response(roundTripPng(), 200, ['Content-Type' => 'image/png'])]);
    Blueprint::factory()->navigation()->create(['key' => 'navigation']);
    Language::factory()->default()->create();
});

function roundTripPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z3h8AAAAASUVORK5CYII=', true);
}

function roundTripPage(Site $site, string $slug): Page
{
    return $site->pages()->with('translations')->get()
        ->first(static fn (Page $page): bool => ($page->translations->first()?->meta['slug'] ?? null) === $slug) ?? throw new RuntimeException('Missing page ' . $slug);
}

/** @return array<string, mixed> */
function roundTripComparable(CapellSiteSpecData $spec): array
{
    return [
        'pages' => array_map(static fn (CapellSiteSpecPageData $page): array => [$page->slug, $page->title, $page->properties], $spec->pages),
        'navigations' => array_map(static fn (CapellSiteSpecNavigationData $navigation): array => $navigation->toArray(), $spec->navigations),
        'images' => array_keys($spec->media->images),
    ];
}

it('round-trips navigation, properties and media through export, import onto a new site and re-export with nothing to change', function (): void {
    $site = BuildCapellSiteFromSpecAction::run(CapellSiteSpecData::validateAndCreate([
        'site' => ['name' => 'Harbour Garage'],
        'theme' => ['key' => 'default'],
        'pages' => [
            ['name' => 'Home', 'slug' => 'home', 'title' => 'Welcome', 'pageType' => 'default', 'order' => 0, 'sections' => [['type' => 'content', 'content' => '<p>Home.</p>']]],
            ['name' => 'About', 'slug' => 'about', 'title' => 'About us', 'pageType' => 'default', 'order' => 1, 'sections' => [['type' => 'content', 'content' => '<p>About.</p>']]],
        ],
        'navigations' => [['key' => 'main', 'name' => 'Primary', 'pageSlugs' => ['home', 'about']]],
        'initialVisibility' => 'public',
        'acknowledgePublic' => true,
    ]));

    $set = PropertySet::query()->create(['key' => 'garage.details', 'name' => 'Garage']);
    $definition = PropertyDefinition::factory()->create(['property_set_id' => $set->id, 'key' => 'sku', 'type' => PropertyType::Text, 'multiple' => false, 'agent_visible' => true]);
    BlueprintPropertySet::query()->create(['blueprint_id' => Blueprint::query()->pageType()->where('key', 'default')->firstOrFail()->id, 'property_set_id' => $set->id]);
    SetPagePropertyValuesAction::run(roundTripPage($site, 'about'), [new PropertyValueData($definition->key, PropertyType::Text, 'GAR-1')]);
    roundTripPage($site, 'about')->addMediaFromString(roundTripPng())->usingFileName('shop.png')->toMediaCollection('image');

    $export = ExportSiteSpecAction::run($site->refresh(), true);

    expect(roundTripComparable($export->spec))->toBe([
        'pages' => [['home', 'Welcome', []], ['about', 'About us', ['garage.details.sku' => 'GAR-1']]],
        'navigations' => [['key' => 'main', 'pageSlugs' => ['home', 'about'], 'name' => 'Primary']],
        'images' => ['about'],
    ])->and(array_filter($export->omittedParts))->toBe([])
        ->and(PlanSiteSpecAction::run($export->spec, $site)->hasChanges())->toBeFalse();

    // Give the source a new identity, so the import builds a second site instead of matching the first.
    $site->update(['name' => 'Archived source site']);
    $site->siteDomains->each(static fn (SiteDomain $domain): bool => $domain->update(['domain' => 'archived-source.test']));

    $imported = BuildCapellSiteFromSpecAction::run(CapellSiteSpecData::validateAndCreate($export->spec->toArray()));
    $reexport = ExportSiteSpecAction::run($imported, true);

    expect($imported->getKey())->not->toBe($site->getKey())
        ->and(roundTripPage($imported, 'about')->getMedia('image'))->toHaveCount(1)
        ->and(roundTripComparable($reexport->spec))->toBe(roundTripComparable($export->spec))
        ->and(array_filter($reexport->omittedParts))->toBe([])
        ->and(PlanSiteSpecAction::run($reexport->spec, $imported)->hasChanges())->toBeFalse();
});
