<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Navigation\Enums\NavigationHandle;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Creator\NavigationCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SetupNavigationPackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        $reporter ??= new NullProgressReporter;
        $names = $this->names($arguments['sites'] ?? $arguments['--sites'] ?? null);
        $sites = $this->sites($names);
        $found = $sites->map(static fn (Site $site): string => mb_strtolower($site->name))->all();

        // A site that was renamed since the install is not found by its first name. Without this line setup reads as done.
        foreach ($names as $name) {
            if (! in_array(mb_strtolower($name), $found, true)) {
                $reporter->report(sprintf('Skipping "%s": no site has this name.', $name));
            }
        }

        $sites->each(function (Site $site) use ($reporter): void {
            $reporter->report(sprintf('Setting up navigation for "%s"', $site->name));

            $home = Page::getSiteHomePage($site);

            if (! $home instanceof Page) {
                $reporter->report(sprintf('Skipping site "%s": no home page found.', $site->name));

                return;
            }

            $sitemapPage = $site->getFirstPageByType('sitemap');
            $navigationCreator = resolve(NavigationCreator::class);

            if ($this->isMissing($site, NavigationHandle::Main)) {
                $navigationCreator->mainNavigation(site: $site, home: $home);
            }

            if ($this->isMissing($site, NavigationHandle::Footer)) {
                $navigationCreator->footerNavigation(site: $site);
            }

            if ($this->isMissing($site, NavigationHandle::SubFooter)) {
                $navigationCreator->subFooterNavigation(
                    site: $site,
                    pages: $sitemapPage instanceof Page ? new Collection([$sitemapPage]) : null,
                );
            }
        });

        $reporter->report('Navigation setup complete.');
    }

    /** A menu that is there belongs to the people who edit it: an item they took out stays out. */
    private function isMissing(Site $site, NavigationHandle $menu): bool
    {
        return Navigation::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $site->language_id)
            ->where('key', $menu->value)
            ->doesntExist();
    }

    /**
     * @param  mixed  $names  the names of the sites as a list or as one text with commas
     * @return list<string>
     */
    private function names(mixed $names): array
    {
        if (is_string($names)) {
            $names = explode(',', $names);
        }

        return is_array($names)
            ? array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && $name !== ''))
            : [];
    }

    /**
     * @param  list<string>  $names  every site when empty
     * @return Collection<int, Site>
     */
    private function sites(array $names): Collection
    {
        return Site::query()
            ->with(['language', 'languages', 'translations'])
            ->when($names !== [], fn (Builder $query): Builder => $query->whereIn('name', $names))
            ->get();
    }
}
