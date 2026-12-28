<?php

declare(strict_types=1);

namespace Capell\Navigation\Casts;

use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Support\NavigationItemList;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Override;
use Spatie\LaravelData\DataCollection;

/**
 * The one place where a menu's items are stored and read. {@see NavigationItemList} has the two shapes.
 *
 * @implements CastsAttributes<DataCollection<int|string, NavigationItemData>|null, DataCollection<int|string, NavigationItemData>|array<array-key, mixed>|null>
 */
final class NavigationItemsCast implements CastsAttributes
{
    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): ?DataCollection
    {
        $items = is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : null;

        return is_array($items) ? $this->collection(NavigationItemList::keyed($items)) : null;
    }

    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DataCollection) {
            $value = $value->all();
        }

        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        throw_unless(is_array($value), InvalidArgumentException::class, 'The items of a menu must be an array.');

        $items = json_decode($this->collection($value)->include('*')->toJson(), true, flags: JSON_THROW_ON_ERROR);

        return json_encode(NavigationItemList::stored(is_array($items) ? $items : []), JSON_THROW_ON_ERROR);
    }

    /** The order of the items is a change. The order of the settings inside one is not: MySQL sorts those too. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        $first = $this->get($model, $key, $firstValue, []);
        $second = $this->get($model, $key, $secondValue, []);

        if ($first === null || $second === null) {
            return $first === $second;
        }

        return $this->withSortedKeys(NavigationItemList::stored($first->toArray())) === $this->withSortedKeys(NavigationItemList::stored($second->toArray()));
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return DataCollection<int|string, NavigationItemData>
     */
    private function collection(array $items): DataCollection
    {
        return new DataCollection(NavigationItemData::class, array_map(
            static fn (mixed $item): NavigationItemData => $item instanceof NavigationItemData ? $item : NavigationItemData::from($item),
            $items,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function withSortedKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->withSortedKeys($item) : $item, $value);
    }
}
