<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Navigation\Models\Navigation;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/**
 * Changes only the order and nesting of a menu's items.
 *
 * The browser sends back a tree of item references, never item content: each
 * item is rebuilt from the saved menu, so a reorder cannot add, drop or edit an
 * item, and a menu changed by someone else since the screen opened is refused.
 *
 * @method static void run(Navigation $navigation, array<array-key, mixed> $tree)
 */
class ReorderNavigationItemsAction
{
    use AsFake;
    use AsObject;

    /**
     * The menu's items as a reorderable tree, keyed by a reference for each item.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function treeFor(Navigation $navigation): array
    {
        return self::present(self::items($navigation), '');
    }

    /**
     * @param  array<array-key, mixed>  $tree
     */
    public function handle(Navigation $navigation, array $tree): void
    {
        DB::transaction(function () use ($navigation, $tree): void {
            /** @var Navigation|null $locked */
            $locked = $navigation->newQuery()->whereKey($navigation->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Navigation) {
                return;
            }

            $index = self::index(self::items($locked));
            $seen = [];
            $items = $this->rebuild($tree, $index, $seen);

            if (count($seen) !== count($index)) {
                throw ValidationException::withMessages([
                    'items' => (string) __('capell-navigation::navigation.reorder.changed'),
                ]);
            }

            $locked->update(['items' => $items]);
        });
    }

    /**
     * Every item, wherever it sits in the tree, under a reference that is stable
     * for as long as the saved menu does not change.
     *
     * @param  array<int|string, mixed>  $items
     * @return array<string, array{key: int|string, item: array<string, mixed>}>
     */
    private static function index(array $items, string $prefix = ''): array
    {
        $index = [];
        $position = 0;

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $reference = 'item-' . hash('xxh128', $prefix . '/' . $position . ':' . $key);
            $children = is_array($item['children'] ?? null) ? $item['children'] : [];
            $item['children'] = [];
            $index[$reference] = ['key' => $key, 'item' => $item];
            $index += self::index($children, $reference);
            $position++;
        }

        return $index;
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return array<string, array<string, mixed>>
     */
    private static function present(array $items, string $prefix): array
    {
        $tree = [];
        $position = 0;

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $reference = 'item-' . hash('xxh128', $prefix . '/' . $position . ':' . $key);
            $children = is_array($item['children'] ?? null) ? $item['children'] : [];
            $tree[$reference] = [
                'label' => self::label($item),
                'children' => self::present($children, $reference),
            ];
            $position++;
        }

        return $tree;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function label(array $item): string
    {
        $label = $item['label'] ?? null;

        if (is_string($label) && $label !== '') {
            return $label;
        }

        $data = is_array($item['data'] ?? null) ? $item['data'] : [];
        $type = $data['pageable_type'] ?? null;
        $id = $data['pageable_id'] ?? null;

        if (is_string($type) && (is_int($id) || is_string($id))) {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (is_string($class) && class_exists($class)) {
                $name = $class::query()->whereKey($id)->value('name');

                if (is_string($name) && $name !== '') {
                    return $name;
                }
            }
        }

        $url = $data['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : (string) __('capell-navigation::navigation.reorder.untitled');
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function items(Navigation $navigation): array
    {
        if ($navigation->items instanceof DataCollection) {
            return $navigation->items->toArray();
        }

        return is_array($navigation->items) ? $navigation->items : [];
    }

    /**
     * @param  array<array-key, mixed>  $tree
     * @param  array<string, array{key: int|string, item: array<string, mixed>}>  $index
     * @param  array<string, true>  $seen
     * @return array<int|string, array<string, mixed>>
     */
    private function rebuild(array $tree, array $index, array &$seen): array
    {
        $level = [];

        foreach ($tree as $reference => $node) {
            $reference = (string) $reference;

            if (! isset($index[$reference]) || isset($seen[$reference])) {
                throw ValidationException::withMessages([
                    'items' => (string) __('capell-navigation::navigation.reorder.changed'),
                ]);
            }

            $seen[$reference] = true;
            $item = $index[$reference]['item'];
            $children = is_array($node) && is_array($node['children'] ?? null) ? $node['children'] : [];
            $item['children'] = $this->rebuild($children, $index, $seen);

            $key = $index[$reference]['key'];
            $level[array_key_exists($key, $level) ? (string) Str::uuid() : $key] = $item;
        }

        return $level;
    }
}
