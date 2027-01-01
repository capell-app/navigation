<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Navigation\Support\PageMenuAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/**
 * @method static bool run(Pageable $page, Navigation $navigation, ?string $label = null, ?Authenticatable $actor = null, string $place = NavigationPlaces::END)
 */
class AddPageToNavigationAction
{
    use AsFake;
    use AsObject;

    /**
     * Pass the person asking as $actor when a person, not the system, chose the menu: the
     * page is then added only when they may change that menu from this page.
     *
     * False when the item named by the place is gone, and the page went to the end of that level instead.
     */
    public function handle(Pageable $page, Navigation $navigation, ?string $label = null, ?Authenticatable $actor = null, string $place = NavigationPlaces::END): bool
    {
        throw_if(
            $actor instanceof Authenticatable && ! PageMenuAccess::allows($actor, $navigation, $page),
            AuthorizationException::class,
        );

        return DB::transaction(function () use ($label, $navigation, $page, $place): bool {
            if ($navigation->getKey() === null) {
                return true;
            }

            /** @var Navigation $lockedNavigation */
            $lockedNavigation = $navigation->newQuery()
                ->whereKey($navigation->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedNavigation instanceof Navigation) {
                return true;
            }

            if ($this->pageExistsInNavigation($lockedNavigation, $page)) {
                return true;
            }

            $placed = NavigationPlaces::insert($this->navigationItemsArray($lockedNavigation), $place, (string) Str::uuid(), [
                'label' => $label,
                'type' => NavigationItemType::Page->value,
                'data' => [
                    'site_id' => $page->site_id,
                    'pageable_id' => (int) $page->getKey(),
                    'pageable_type' => $page->getMorphClass(),
                ],
                'children' => [],
            ]);

            $lockedNavigation->update(['items' => $placed['items']]);

            return $placed['found'];
        });
    }

    private function pageExistsInNavigation(Navigation $navigation, Pageable $page): bool
    {
        return $this->itemsContainPage($this->navigationItemsIterable($navigation), $page);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function navigationItemsArray(Navigation $navigation): array
    {
        if ($navigation->items instanceof DataCollection) {
            return $navigation->items->toArray();
        }

        return is_array($navigation->items) ? $navigation->items : [];
    }

    /**
     * @return iterable<array-key, array<string, mixed>|NavigationItemData>
     */
    private function navigationItemsIterable(Navigation $navigation): iterable
    {
        if ($navigation->items instanceof DataCollection) {
            return $navigation->items->toCollection();
        }

        return is_array($navigation->items) ? $navigation->items : [];
    }

    /**
     * @param  iterable<array-key, array<string, mixed>|NavigationItemData>  $items
     */
    private function itemsContainPage(iterable $items, Pageable $page): bool
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                $item = NavigationItemData::from($item);
            }

            if (! $item instanceof NavigationItemData) {
                continue;
            }

            if ($item->type === NavigationItemType::Page
                && ($item->data['pageable_type'] ?? null) === $page->getMorphClass()
                && (int) ($item->data['pageable_id'] ?? 0) === $page->getKey()) {
                return true;
            }

            if ($this->itemsContainPage($item->children?->toCollection() ?? [], $page)) {
                return true;
            }
        }

        return false;
    }
}
