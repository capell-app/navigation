<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/**
 * What each item of a menu is called, at every level, under the item's key: its own name, or the name of the
 * page it leads to, or its address.
 *
 * @method static array<array-key, string> run(Navigation $menu)
 */
final class ResolveNavigationItemNamesAction
{
    use AsFake;
    use AsObject;

    /** @return array<array-key, string> */
    public function handle(Navigation $menu): array
    {
        /** @var array<int|string, array<string, mixed>> $items */
        $items = $menu->items instanceof DataCollection ? $menu->items->toArray() : ($menu->items ?? []);
        $pages = [];

        foreach (ResolveNavigationItemModelsAction::run($items, $menu->site_id) as $page) {
            $name = $page->getAttribute('name');
            $id = $page->getKey();

            if (is_string($name) && $name !== '' && is_numeric($id)) {
                $pages[$page->getMorphClass()][(int) $id] = $name;
            }
        }

        return $this->names($items, $pages);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<string, array<int, string>>  $pages  page names under their type and id
     * @return array<array-key, string>
     */
    private function names(array $items, array $pages): array
    {
        $names = [];

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $type = data_get($item, 'data.pageable_type');
            $id = data_get($item, 'data.pageable_id');
            $page = ($item['type'] ?? null) === NavigationItemType::Page->value && is_string($type) && is_numeric($id)
                ? $pages[$type][(int) $id] ?? null
                : null;
            $wanted = array_filter(
                [$item['label'] ?? null, $page, data_get($item, 'data.url')],
                static fn (mixed $name): bool => is_string($name) && $name !== '',
            );

            $names[$key] = (string) (reset($wanted) ?: __('capell-navigation::navigation.reorder.untitled'));
            $names += $this->names(is_array($item['children'] ?? null) ? $item['children'] : [], $pages);
        }

        return $names;
    }
}
