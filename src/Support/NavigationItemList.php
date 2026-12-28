<?php

declare(strict_types=1);

namespace Capell\Navigation\Support;

/**
 * The two shapes of a menu's items.
 *
 * Stored, items and their children are a list, and each item holds its own key. MySQL sorts the keys of a JSON object
 * when it stores it, so items under keys would come back in the order of those keys. In use, items are keyed again: the
 * menu editor names an item by its key while it is moved, edited or nested.
 */
final class NavigationItemList
{
    /** An item is named in form state paths and in the browser, which reorders whole numbers and splits at dots. */
    private const string SAFE_KEY = '/\A(?!\d+\z)[A-Za-z0-9_-]+\z/';

    /**
     * Accepts a list as well as items under keys, and keeps every item and its place.
     *
     * @param  array<array-key, mixed>  $items
     * @return list<mixed>
     */
    public static function stored(array $items): array
    {
        $taken = [];

        return self::listed($items, '', $taken);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    public static function keyed(array $items): array
    {
        return self::underKeys(self::stored($items));
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<string, true>  $taken
     * @return list<mixed>
     */
    private static function listed(array $items, string $parent, array &$taken): array
    {
        $list = [];

        foreach ($items as $outerKey => $item) {
            if (! is_array($item)) {
                $list[] = $item;

                continue;
            }

            $place = $parent . '/' . count($list);
            $key = self::freeKey([$item['key'] ?? null, $outerKey], $place, $taken);
            $taken[$key] = true;
            $item['key'] = $key;

            if (is_array($item['children'] ?? null)) {
                $item['children'] = self::listed($item['children'], $place, $taken);
            }

            $list[] = $item;
        }

        return $list;
    }

    /**
     * An item without a key gets one from its place, so reading a menu twice names its items alike.
     *
     * @param  list<mixed>  $wanted
     * @param  array<string, true>  $taken
     */
    private static function freeKey(array $wanted, string $place, array $taken): string
    {
        foreach ($wanted as $key) {
            if (is_string($key) && trim($key) !== '' && ! isset($taken[$key])) {
                return $key;
            }
        }

        $attempt = 0;

        do {
            $key = 'item-' . hash('xxh128', $place . '#' . $attempt++);
        } while (isset($taken[$key]));

        return $key;
    }

    /**
     * @param  list<mixed>  $items
     * @return array<array-key, mixed>
     */
    private static function underKeys(array $items): array
    {
        $keyed = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                $keyed[] = $item;

                continue;
            }

            if (is_array($item['children'] ?? null)) {
                $item['children'] = self::underKeys(array_values($item['children']));
            }

            $key = is_string($item['key'] ?? null) ? $item['key'] : '';
            $keyed[preg_match(self::SAFE_KEY, $key) === 1 ? $key : 'item-' . hash('xxh128', $key)] = $item;
        }

        return $keyed;
    }
}
