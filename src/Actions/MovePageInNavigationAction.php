<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Navigation\Support\PageMenuAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/**
 * Moves the page's item to another place in the same menu, with its settings and everything under it. A page
 * that is in the menu more than once is moved from where it comes first.
 *
 * @method static bool run(Pageable $page, Navigation $navigation, string $place, Authenticatable $actor)
 */
class MovePageInNavigationAction
{
    use AsFake;
    use AsObject;

    /**
     * False when the item named by the place is gone, and the page went to the end of that level instead.
     */
    public function handle(Pageable $page, Navigation $navigation, string $place, Authenticatable $actor): bool
    {
        throw_unless(PageMenuAccess::allows($actor, $navigation, $page), AuthorizationException::class);

        return DB::transaction(function () use ($navigation, $page, $place): bool {
            $locked = $navigation->newQuery()->whereKey($navigation->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Navigation) {
                return true;
            }

            $items = $locked->items instanceof DataCollection ? $locked->items->toArray() : (array) $locked->items;
            $key = NavigationPlaces::keyOfPage($items, $page);

            if ($key === null) {
                return true;
            }

            ['items' => $others, 'item' => $item] = NavigationPlaces::take($items, $key);

            if ($item === null) {
                return true;
            }

            $placed = NavigationPlaces::insert($others, $place, (string) $key, $item);
            $placed['items'] = NavigationPlaces::keepLimitsUnder($items, $placed['items'], $key);

            if ($placed['items'] !== $items) {
                $locked->update(['items' => $placed['items']]);
            }

            return $placed['found'];
        });
    }
}
