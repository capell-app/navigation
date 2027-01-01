<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecNavigationData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Creator\NavigationCreator;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Override;
use RuntimeException;

/**
 * @method static void run(CapellSiteSpecData $spec, Site $site, array<string, Page> $pagesBySlug)
 */
final class ApplyNavigationSiteSpecAction implements SiteSpecApplier
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly NavigationCreator $navigationCreator,
    ) {}

    #[Override]
    public function key(): string
    {
        return 'navigation';
    }

    /** @param array<string, Page> $pagesBySlug */
    #[Override]
    public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
    {
        $this->handle($spec, $site, $pagesBySlug);
    }

    /** @param array<string, Page> $pagesBySlug */
    public function handle(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
    {
        $language = $site->language;

        throw_unless($language instanceof Language, RuntimeException::class, 'Unable to resolve a language for SiteSpec navigation application.');

        foreach ($spec->navigations as $navigationSpec) {
            $place = sprintf('navigation:%s:%s', $navigationSpec->key, $language->id);
            $current = $this->current($navigationSpec->key, $site, $language);

            if ($this->isTheirs($spec, $site, $place, $current)) {
                continue;
            }

            $navigation = $this->navigationCreator->footerNavigation(
                site: $site,
                language: $language,
                key: $navigationSpec->key,
            );

            $navigation->forceFill([
                'name' => $navigationSpec->name ?? $navigation->name,
                'items' => $this->items($navigationSpec, $site, $language, $pagesBySlug),
            ])->save();

            SiteSpecWrites::remember($site, $place, $this->stored($navigation->refresh()));
        }
    }

    /**
     * A menu somebody changed or removed since a spec wrote it stays as they left it. One no spec is known to have
     * written is theirs once somebody has saved it; the menu an install makes is not.
     */
    private function isTheirs(CapellSiteSpecData $spec, Site $site, string $place, ?Navigation $current): bool
    {
        if (SiteSpecWrites::knows($site, $place)) {
            return ! SiteSpecWrites::mayWrite($site, $place, $current instanceof Navigation ? $this->stored($current) : null);
        }

        // A draft SiteSpec, such as guided setup's, never takes a saved menu, also not when it may write over changes.
        return $current?->updated_by !== null && ($spec->initialVisibility !== 'public' || ! SiteSpecWrites::writesOverChanges());
    }

    private function current(string $key, Site $site, Language $language): ?Navigation
    {
        return Navigation::query()->whereBelongsTo($site)->whereBelongsTo($language)->where('key', $key)->first();
    }

    /** @return array{name: mixed, items: mixed} */
    private function stored(Navigation $navigation): array
    {
        return ['name' => $navigation->name, 'items' => $navigation->items];
    }

    /**
     * @param  array<string, Page>  $pagesBySlug
     * @return list<array<string, mixed>>
     */
    private function items(
        CapellSiteSpecNavigationData $navigationSpec,
        Site $site,
        Language $language,
        array $pagesBySlug,
    ): array {
        return array_map(function (string $pageSlug) use ($language, $navigationSpec, $pagesBySlug, $site): array {
            $page = $pagesBySlug[$pageSlug] ?? null;

            throw_unless($page instanceof Page, RuntimeException::class, sprintf(
                'Navigation [%s] references missing page slug [%s].',
                $navigationSpec->key,
                $pageSlug,
            ));

            $page->setRelation('site', $site);

            return [
                'label' => NavigationCreator::getPageNavigationLabel($page, $language),
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'site_id' => $site->getKey(),
                    'pageable_id' => $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ];
        }, $navigationSpec->pageSlugs);
    }
}
