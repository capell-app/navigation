<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Data\NavigationItemAvailabilityData;
use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Enums\NavigationItemVisibility;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\SafeUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/** @method static list<NavigationItemAvailabilityData> run(Navigation $navigation) */
final class CheckSavedNavigationItemsAction
{
    use AsFake;
    use AsObject;

    /** @return list<NavigationItemAvailabilityData> */
    public function handle(Navigation $navigation): array
    {
        Gate::authorize('update', $navigation);
        $saved = $navigation->fresh();

        if ($saved === null) {
            return [];
        }

        Gate::authorize('update', $saved);
        $items = $saved->items;

        if (! $items instanceof DataCollection) {
            $items = NavigationItemData::collect($items ?? [], DataCollection::class);
        }

        /** @var list<NavigationItemData> $itemList */
        $itemList = $items->all();

        return $this->checkItems($saved, $itemList);
    }

    /**
     * @param  iterable<NavigationItemData>  $items
     * @return list<NavigationItemAvailabilityData>
     */
    private function checkItems(Navigation $navigation, iterable $items, string $parent = '', bool $parentOmitted = false): array
    {
        $rows = [];
        $index = 0;

        foreach ($items as $item) {
            $index++;
            $position = $parent === '' ? (string) $index : $parent . '.' . $index;
            $status = $this->status($navigation, $item, $parentOmitted);
            $rows[] = new NavigationItemAvailabilityData($position, $status, $this->label($navigation, $item));
            /** @var list<NavigationItemData> $childItems */
            $childItems = $item->children?->all() ?? [];
            $rows = [...$rows, ...$this->checkItems(
                $navigation,
                $childItems,
                $position,
                in_array($status, ['hidden', 'audience', 'parent_omitted', 'not_published', 'target_disabled', 'not_in_language', 'unavailable'], true),
            )];
        }

        return $rows;
    }

    private function label(Navigation $navigation, NavigationItemData $item): ?string
    {
        $label = trim((string) $item->label);

        if ($label !== '') {
            return $label;
        }

        $name = $item->type === NavigationItemType::Page ? $this->targetPage($navigation, $item)?->getAttribute('name') : null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function status(Navigation $navigation, NavigationItemData $item, bool $parentOmitted): string
    {
        if ($parentOmitted) {
            return 'parent_omitted';
        }

        if (! $item->is_visible) {
            return 'hidden';
        }

        $rawVisibility = $item->data['visibility'] ?? null;
        $visibility = is_string($rawVisibility)
            ? NavigationItemVisibility::tryFrom($rawVisibility) ?? NavigationItemVisibility::Everyone
            : NavigationItemVisibility::Everyone;
        $ability = $item->data['ability'] ?? null;
        $anonymousCanSee = match ($visibility) {
            NavigationItemVisibility::Everyone, NavigationItemVisibility::Guests => true,
            NavigationItemVisibility::Ability => is_string($ability) && $ability !== '' && Gate::forUser(null)->allows($ability),
            NavigationItemVisibility::Authenticated, NavigationItemVisibility::Role => false,
        };

        if (! $anonymousCanSee) {
            return 'audience';
        }

        if ($item->type !== NavigationItemType::Page) {
            if ($item->type === NavigationItemType::Heading) {
                return 'ready';
            }

            $url = $item->data['url'] ?? null;

            return is_string($url) && SafeUrl::isSafe($url) ? 'ready' : 'invalid_url';
        }

        $page = $this->targetPage($navigation, $item);

        if ($page === null) {
            return 'unavailable';
        }

        if (! $page::query()->whereKey($page->getKey())->publishedDate()->exists()) {
            return 'not_published';
        }

        $pageId = $page->getKey();
        $siteId = $page->getAttribute('site_id');

        if (! is_int($pageId) || ! is_int($siteId)) {
            return 'unavailable';
        }

        if (ResolvePublicNavigationPagesAction::run($page::class, [$pageId], $siteId)->isEmpty()) {
            return 'target_disabled';
        }

        return $navigation->language !== null
            && ResolvePublicNavigationPagesAction::run($page::class, [$pageId], $siteId, $navigation->language)->isEmpty()
                ? 'not_in_language'
                : 'ready';
    }

    /**
     * The page an item links to, only when the menu's site has it and the reader may see it.
     */
    private function targetPage(Navigation $navigation, NavigationItemData $item): (Model&Pageable)|null
    {
        $type = $item->data['pageable_type'] ?? null;
        $id = $item->data['pageable_id'] ?? null;
        $modelClass = is_string($type) ? Relation::getMorphedModel($type) ?? $type : null;

        if (! is_string($modelClass) || ! in_array($modelClass, ResolvePublicPageableMorphTypesAction::run(), true)
            || ! is_subclass_of($modelClass, Model::class) || ! is_subclass_of($modelClass, Pageable::class)
            || ! is_numeric($id)) {
            return null;
        }

        /** @var class-string<Model&Pageable<Model>> $modelClass */
        $page = SiteScope::applyForCurrentActor($modelClass::query(), denyWhenMissingActor: true)
            ->when($navigation->site_id !== null, fn (Builder $query): Builder => $query->where('site_id', $navigation->site_id))
            ->find((int) $id);

        return $page === null || Gate::denies('view', $page) ? null : $page;
    }
}
