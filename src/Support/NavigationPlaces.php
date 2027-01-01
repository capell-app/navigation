<?php

declare(strict_types=1);

namespace Capell\Navigation\Support;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Enums\NavigationItemVisibility;
use Illuminate\Support\Str;

/**
 * Where in a menu an item goes: "start", "end", "after:<path>" or "inside:<path>".
 *
 * The path is the keys of the items above the named one and its own key, such as "services/prices". It is
 * kept whole so that a place still has a level to fall back to when somebody removed the named item.
 *
 * @phpstan-type Items array<array-key, mixed>
 */
final class NavigationPlaces
{
    public const string START = 'start';

    public const string END = 'end';

    /** Where the page is already. Only a window that moves it offers this, and it changes nothing. */
    public const string CURRENT = 'current';

    private const string AFTER = 'after';

    private const string INSIDE = 'inside';

    /** Spaces that a browser keeps, one step for each level. */
    private const string INDENT = "\u{2003}";

    /**
     * Every place in the menu, in the order of the menu, with the levels indented.
     *
     * @param  Items  $items
     * @param  array<array-key, string>  $names  each item's name under its key
     * @return array<string, string>
     */
    public static function options(array $items, array $names): array
    {
        return [
            self::START => (string) __('capell-navigation::generic.place_start'),
            self::END => (string) __('capell-navigation::generic.place_end'),
            ...self::itemOptions($items, $names, [], self::countItems($items) === 1),
        ];
    }

    /**
     * Puts the item at the place and leaves every other item as and where it is. When the named item is gone,
     * the item goes to the end of the nearest level that is still there, and "found" is false.
     *
     * @param  Items  $items
     * @param  Items  $item
     * @return array{items: Items, found: bool}
     */
    public static function insert(array $items, string $place, string $key, array $item): array
    {
        [$kind, $path] = self::parse($place);
        $added = [$key => $item];

        if ($kind === self::START) {
            return ['items' => $added + $items, 'found' => true];
        }

        if ($path === []) {
            return ['items' => $items + $added, 'found' => $kind === self::END];
        }

        $target = self::pathTo($items, $path[array_key_last($path)]);

        // Checked here too, not only in options(): a place can be typed by hand, or be older than the setting.
        if ($target !== null && ! ($kind === self::INSIDE && self::fillsItself($items, $target))) {
            return [
                'items' => $kind === self::INSIDE
                    ? self::changeLevel($items, $target, static fn (array $level): array => $level + $added)
                    : self::changeLevel($items, array_slice($target, 0, -1), static fn (array $level): array => self::insertAfter($level, $target[array_key_last($target)], $added)),
                'found' => true,
            ];
        }

        foreach (array_reverse(array_slice($path, 0, -1)) as $parent) {
            $level = self::pathTo($items, $parent);

            if ($level !== null && ! self::fillsItself($items, $level)) {
                return ['items' => self::changeLevel($items, $level, static fn (array $children): array => $children + $added), 'found' => false];
            }
        }

        return ['items' => $items + $added, 'found' => false];
    }

    /**
     * The same place in another menu, such as the same menu in another language: by the page or address the items
     * lead to, or by their keys. An item without a counterpart keeps its key, so that insert() falls back.
     *
     * @param  Items  $from
     * @param  Items  $to
     */
    public static function translate(string $place, array $from, array $to): string
    {
        [$kind, $path] = self::parse($place);

        if ($path === []) {
            return $place;
        }

        return $kind . ':' . implode('/', array_map(static function (string $key) use ($from, $to): string {
            $target = self::target(self::find($from, $key));

            // A copied menu keeps its keys, also for an item that was given another page since.
            if ($target === null || self::target(self::find($to, $key)) === $target) {
                return $key;
            }

            return (string) (self::keyWithTarget($to, $target) ?? $key);
        }, $path));
    }

    /**
     * The keys from the top level down to the item, or null when the menu does not have it.
     *
     * @param  Items  $items
     * @return non-empty-list<array-key>|null
     */
    public static function pathTo(array $items, int|string $wanted): ?array
    {
        foreach ($items as $key => $item) {
            if ((string) $key === (string) $wanted) {
                return [$key];
            }

            $path = self::pathTo(self::children($item), $wanted);

            if ($path !== null) {
                return [$key, ...$path];
            }
        }

        return null;
    }

    /**
     * The item that comes just before it on its level, or null when it is the first.
     *
     * @param  Items  $items
     */
    public static function keyBefore(array $items, int|string $wanted): ?string
    {
        $path = self::pathTo($items, $wanted) ?? [];

        foreach (array_slice($path, 0, -1) as $key) {
            $items = self::children($items[$key]);
        }

        $keys = array_map(strval(...), array_keys($items));
        $position = array_search((string) $wanted, $keys, true);

        return is_int($position) && $position > 0 ? $keys[$position - 1] : null;
    }

    /**
     * @param  Items  $items
     * @return array{items: Items, item: Items|null}
     */
    public static function take(array $items, int|string $key): array
    {
        $path = self::pathTo($items, $key);
        $item = $path === null ? null : self::find($items, $key);

        if ($path === null || $item === null) {
            return ['items' => $items, 'item' => null];
        }

        return [
            'items' => self::changeLevel($items, array_slice($path, 0, -1), static fn (array $level): array => array_diff_key($level, [$path[array_key_last($path)] => true])),
            'item' => $item,
        ];
    }

    /**
     * The menu without the page, wherever it stands. What stands under it moves up to its place, in the same order,
     * and shows to nobody who could not see it there. Say $wasUnseen when visitors did not see the page at all.
     *
     * @param  Items  $items
     * @return Items
     */
    public static function without(array $items, Pageable $page, bool $wasUnseen = false): array
    {
        $target = self::pageTarget($page);

        return $target === null ? $items : self::withoutTarget($items, $target, $wasUnseen);
    }

    /**
     * What stands under a moved item still shows to nobody who could not see it in the submenu that the item left.
     *
     * @param  Items  $before
     * @param  Items  $after
     * @return Items
     */
    public static function keepLimitsUnder(array $before, array $after, int|string $key): array
    {
        $path = self::pathTo($after, $key);

        if ($path === null) {
            return $after;
        }

        $left = array_diff(array_slice(self::pathTo($before, $key) ?? [], 0, -1), $path);

        return self::changeLevel($after, $path, static function (array $children) use ($before, $left): array {
            foreach (array_reverse($left) as $parent) {
                $children = array_map(static fn (mixed $child): mixed => self::withLimitsOf($child, self::find($before, $parent), false), $children);
            }

            return $children;
        });
    }

    /**
     * How many items stand under the page, at every level, not counting the page itself.
     *
     * @param  Items  $items
     */
    public static function countUnder(array $items, Pageable $page): int
    {
        $count = 0;

        foreach ($items as $item) {
            $children = self::children($item);
            $count += self::target($item) !== null && self::target($item) === self::pageTarget($page)
                ? self::countAll(self::without($children, $page))
                : self::countUnder($children, $page);
        }

        return $count;
    }

    /**
     * The key of the first item that leads to the page.
     *
     * @param  Items  $items
     */
    public static function keyOfPage(array $items, Pageable $page): int|string|null
    {
        $target = self::pageTarget($page);

        return $target === null ? null : self::keyWithTarget($items, $target);
    }

    /**
     * @param  Items  $items
     * @param  array<array-key, string>  $names
     * @param  list<array-key>  $above
     * @return array<string, string>
     */
    private static function itemOptions(array $items, array $names, array $above, bool $isOnlyItem = false): array
    {
        $options = [];

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $path = implode('/', [...$above, $key]);
            $indent = str_repeat(self::INDENT, count($above) * 2);
            $name = ['item' => $names[$key] ?? (string) __('capell-navigation::navigation.reorder.untitled')];

            // After the only item is the end of the menu, which is offered already.
            if (! $isOnlyItem) {
                $options[self::AFTER . ':' . $path] = $indent . __('capell-navigation::generic.place_after', $name);
            }

            // A submenu that fills itself with sub-pages stops doing so once it holds an item.
            if (! (bool) data_get($item, 'data.auto_children')) {
                $options[self::INSIDE . ':' . $path] = $indent . __('capell-navigation::generic.place_inside', $name);
            }

            $options += self::itemOptions(self::children($item), $names, [...$above, $key]);
        }

        return $options;
    }

    /** @return array{0: string, 1: list<string>} */
    private static function parse(string $place): array
    {
        [$kind, $path] = [...explode(':', $place, 2), ''];

        return match ($kind) {
            self::START => [self::START, []],
            self::AFTER, self::INSIDE => [$kind, array_values(array_filter(explode('/', $path), static fn (string $key): bool => $key !== ''))],
            default => [self::END, []],
        };
    }

    /**
     * @param  Items  $items
     * @param  list<array-key>  $path  the items above the level
     * @param  callable(Items): Items  $change
     * @return Items
     */
    private static function changeLevel(array $items, array $path, callable $change): array
    {
        if ($path === []) {
            return $change($items);
        }

        $key = array_shift($path);
        $item = is_array($items[$key] ?? null) ? $items[$key] : [];
        $items[$key] = [...$item, 'children' => self::changeLevel(self::children($item), $path, $change)];

        return $items;
    }

    /**
     * @param  Items  $level
     * @param  Items  $added
     * @return Items
     */
    private static function insertAfter(array $level, int|string $key, array $added): array
    {
        $position = (int) array_search($key, array_keys($level), true) + 1;

        return array_slice($level, 0, $position, true) + $added + array_slice($level, $position, null, true);
    }

    /**
     * A submenu that lists its sub-pages by itself stops doing so once it holds an item.
     *
     * @param  Items  $items
     * @param  non-empty-list<array-key>  $path
     */
    private static function fillsItself(array $items, array $path): bool
    {
        $item = self::find($items, $path[array_key_last($path)]);

        return (bool) data_get($item, 'data.auto_children') && self::children($item) === [];
    }

    /** @return Items */
    private static function children(mixed $item): array
    {
        return is_array($item) && is_array($item['children'] ?? null) ? $item['children'] : [];
    }

    /**
     * @param  Items  $items
     * @return Items|null
     */
    private static function find(array $items, int|string $key): ?array
    {
        $item = null;

        foreach (self::pathTo($items, $key) ?? [] as $step) {
            $item = $items[$step] ?? null;
            $items = self::children($item);
        }

        return is_array($item) ? $item : null;
    }

    /** @param  Items  $items */
    private static function keyWithTarget(array $items, string $target): int|string|null
    {
        foreach ($items as $key => $item) {
            if (self::target($item) === $target) {
                return $key;
            }

            $below = self::keyWithTarget(self::children($item), $target);

            if ($below !== null) {
                return $below;
            }
        }

        return null;
    }

    /**
     * @param  Items  $items
     * @return Items
     */
    private static function withoutTarget(array $items, string $target, bool $wasUnseen): array
    {
        $kept = [];

        foreach ($items as $key => $item) {
            $children = self::children($item);
            $below = self::withoutTarget($children, $target, $wasUnseen);
            $stays = match (true) {
                self::target($item) === $target => array_map(static fn (mixed $child): mixed => self::withLimitsOf($child, $item, $wasUnseen), $below),
                is_array($item) && $below !== $children => [$key => [...$item, 'children' => $below]],
                default => [$key => $item],
            };

            foreach ($stays as $stayingKey => $staying) {
                // An older menu numbers its items on each level, so one that moves up can meet its own number there.
                $kept[array_key_exists($stayingKey, $kept) ? (string) Str::uuid() : $stayingKey] = $staying;
            }
        }

        return $kept;
    }

    /**
     * A menu leaves out what stands under an item together with that item, so an item that moves up takes over who
     * may see it. One that already has another audience is hidden, as an item can hold only one.
     */
    private static function withLimitsOf(mixed $child, mixed $parent, bool $wasUnseen): mixed
    {
        if (! is_array($child)) {
            return $child;
        }

        $audience = self::audience($parent);
        $own = self::audience($child);

        return match (true) {
            $wasUnseen, data_get($parent, 'is_visible') === false => [...$child, 'is_visible' => false],
            $audience === [], $audience === $own => $child,
            $own === [] => [...$child, 'data' => [...(is_array($child['data'] ?? null) ? $child['data'] : []), ...$audience]],
            default => [...$child, 'is_visible' => false],
        };
    }

    /**
     * The settings that limit who sees the item. Empty when everyone does.
     *
     * @return array<string, mixed>
     */
    private static function audience(mixed $item): array
    {
        $value = data_get($item, 'data.visibility');
        $visibility = is_string($value) ? NavigationItemVisibility::tryFrom($value) : null;

        return match ($visibility) {
            null, NavigationItemVisibility::Everyone => [],
            NavigationItemVisibility::Ability => ['visibility' => $visibility->value, 'ability' => data_get($item, 'data.ability')],
            NavigationItemVisibility::Role => ['visibility' => $visibility->value, 'role' => data_get($item, 'data.role')],
            default => ['visibility' => $visibility->value],
        };
    }

    private static function pageTarget(Pageable $page): ?string
    {
        $id = $page->getKey();

        return is_numeric($id) ? $page->getMorphClass() . '#' . (int) $id : null;
    }

    private static function target(mixed $item): ?string
    {
        $type = data_get($item, 'type');

        if ($type === NavigationItemType::Page->value || $type === NavigationItemType::Page) {
            $id = data_get($item, 'data.pageable_id');
            $morphClass = data_get($item, 'data.pageable_type');

            return is_numeric($id) && is_string($morphClass) ? $morphClass . '#' . (int) $id : null;
        }

        $url = data_get($item, 'data.url');

        return is_string($url) && $url !== '' ? 'url#' . $url : null;
    }

    /** @param  Items  $items */
    private static function countItems(array $items): int
    {
        return count(array_filter($items, is_array(...)));
    }

    /** @param  Items  $items */
    private static function countAll(array $items): int
    {
        return array_sum(array_map(static fn (mixed $item): int => 1 + self::countAll(self::children($item)), $items));
    }
}
