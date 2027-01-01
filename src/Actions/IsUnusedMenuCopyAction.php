<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\Registry\NavigationHandleRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * True when a menu still has the key of a copy, such as "main-2", and no place asks for it.
 *
 * A theme of your own can ask for a menu by any key, and nothing here can see that. So only the key a copy gets by
 * itself counts, never one that somebody chose.
 *
 * @method static bool run(Navigation $navigation)
 */
final class IsUnusedMenuCopyAction
{
    use AsFake;
    use AsObject;

    public function handle(Navigation $navigation): bool
    {
        $key = $navigation->key;

        if (preg_match('/^.+-\d{1,9}$/', $key) !== 1 || array_key_exists($key, NavigationHandleRegistry::options())) {
            return false;
        }

        // Layout Builder's menu widget names its menu by key or by number. Without that package there is no such widget.
        $widget = Relation::getMorphedModel('widget');

        if ($widget === null || ! is_subclass_of($widget, Model::class) || ! Schema::hasTable((new $widget)->getTable())) {
            return true;
        }

        $id = $navigation->id;

        return ! $widget::query()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('meta->navigation', [$key, (string) $id])
                ->orWhereIn('meta->navigation', [$id])
                ->orWhereIn('meta->navigation_id', [$id])
                ->orWhereIn('meta->navigation_id', [(string) $id]))
            ->exists();
    }
}
