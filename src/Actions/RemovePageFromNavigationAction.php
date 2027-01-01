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
 * Takes the page out of a menu, wherever it stands in it. The items under it move up to its place, and show to
 * nobody who could not see them there.
 *
 * @method static void run(Pageable $page, Navigation $navigation, ?Authenticatable $actor = null)
 */
class RemovePageFromNavigationAction
{
    use AsFake;
    use AsObject;

    /**
     * Pass the person asking as $actor when a person, not the system, takes the page out: it then happens only
     * when they may change that menu from this page.
     */
    public function handle(Pageable $page, Navigation $navigation, ?Authenticatable $actor = null): void
    {
        throw_if(
            $actor instanceof Authenticatable && ! PageMenuAccess::allows($actor, $navigation, $page),
            AuthorizationException::class,
        );

        DB::transaction(function () use ($navigation, $page): void {
            // A page that is deleted for good leaves the menus in the bin too.
            $locked = $navigation->newQueryWithoutScopes()->whereKey($navigation->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Navigation) {
                return;
            }

            $items = $locked->items instanceof DataCollection ? $locked->items->toArray() : (array) $locked->items;
            // Visitors did not see what stood under a page in the bin, and deleting the page must not publish it.
            $others = NavigationPlaces::without($items, $page, wasUnseen: $page->deleted_at !== null);

            if ($others !== $items) {
                $locked->update(['items' => $others]);
            }
        });
    }
}
