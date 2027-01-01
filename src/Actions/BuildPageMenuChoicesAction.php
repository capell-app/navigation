<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\PageMenuAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static Collection<array-key, Collection<int, Navigation>> run(Pageable $page, ?Authenticatable $actor)
 */
class BuildPageMenuChoicesAction
{
    use AsFake;
    use AsObject;

    /**
     * The menus of the page's site that do not link to it yet and that the person may change from it,
     * keyed by menu key. A menu kept in several languages is one choice holding each copy in
     * one of the page's languages, or shared by every language.
     *
     * @return Collection<array-key, Collection<int, Navigation>>
     */
    public function handle(Pageable $page, ?Authenticatable $actor): Collection
    {
        if (! $actor instanceof Authenticatable || ! $page instanceof Model || blank($page->getAttribute('site_id'))) {
            return collect();
        }

        $linked = BuildPageNavigationReferencesAction::run($page)
            ->where('site_id', $page->getAttribute('site_id'))
            ->pluck('key')
            ->all();
        $languageIds = $page->translations()->pluck('language_id')->all();

        return Navigation::query()
            ->where('site_id', $page->getAttribute('site_id'))
            ->where(fn ($query) => $query->whereNull('language_id')->orWhereIn('language_id', $languageIds))
            ->whereNotIn('key', $linked)
            ->orderBy('name')
            ->get()
            ->filter(fn (Navigation $menu): bool => PageMenuAccess::allows($actor, $menu, $page))
            ->toBase()
            ->groupBy(fn (Navigation $menu): string => (string) $menu->key);
    }
}
