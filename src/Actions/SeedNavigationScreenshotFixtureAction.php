<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Navigation\Models\Navigation;
use Capell\ScreenshotFixtures\FixtureState;
use RuntimeException;

final class SeedNavigationScreenshotFixtureAction
{
    public function handle(bool $landingPage = false): Page
    {
        $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
        throw_unless(
            app()->environment(['local', 'testing'])
                && in_array(getenv('CAPELL_SCREENSHOT_FIXTURE'), ['1', 'true', 'record-state'], true)
                && is_string($path) && realpath($path) === realpath(base_path())
                && (class_exists(FixtureState::class) && FixtureState::isDisposableApplication(realpath(base_path()))),
            RuntimeException::class,
            'Screenshot fixtures require the explicit disposable local screenshot environment.',
        );

        FixtureState::boot();

        if ($landingPage) {
            $site = FixtureState::selectedSite();

            return Page::query()
                ->where('site_id', $site->id)
                ->where('meta->theme_demo->surface', 'homepage')
                ->whereRelation('blueprint', 'admin->configurator', 'Landing')
                ->whereRelation('pageUrl', ['url' => '/', 'language_id' => $site->language_id])
                ->sole();
        }

        $site = Site::query()->firstOrFail();
        $page = Page::query()->where('site_id', $site->id)->where('name', 'Visiting us')->first();
        // The factory would also make a layout with a made-up name, which the list of layouts shows.
        $page ??= Page::factory()->site($site)->withTranslations(data: ['title' => 'Visiting us'])->create(array_filter([
            'name' => 'Visiting us',
            'layout_id' => Layout::query()->where('key', 'default')->value('id'),
        ]));
        // The factory writes filler text, which the page form shows.
        $page->translations()->update(['content' => '<p>We are on School Lane, two minutes from the bus stop. The door and the toilets are step-free.</p><p>Open Tuesday to Saturday from 10am. There is no need to book, and dogs are welcome.</p>']);
        $home = Page::query()->where('site_id', $site->id)->where('meta->theme_demo->surface', 'homepage')->first();
        $navigation = Navigation::query()->where('site_id', $site->id)->where('key', 'visitor-menu')->first();
        $navigation ??= Navigation::factory()->site($site)->create([
            'key' => 'visitor-menu',
            'name' => 'Visitor menu',
            'language_id' => $site->language_id,
        ]);
        // The factory would make a menu type with a made-up name, which the menu form shows.
        $navigation->blueprint_id = Navigation::query()->where('site_id', $site->id)->where('key', 'main')->value('blueprint_id') ?? $navigation->blueprint_id;
        $navigation->items = array_map(
            static fn (Page $target): array => ['type' => 'page', 'data' => ['pageable_id' => $target->id, 'pageable_type' => $target->getMorphClass()], 'children' => []],
            array_values(array_filter([$home, $page])),
        );
        $navigation->save();

        return $page;
    }
}
