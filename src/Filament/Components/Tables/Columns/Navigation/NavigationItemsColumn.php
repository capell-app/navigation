<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Tables\Columns\Navigation;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Actions\ResolveNavigationItemModelsAction;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The menu's top-level items as chips: the first few by name, then one "+N more"
 * chip for the rest. Hovering the cell lists every item.
 */
class NavigationItemsColumn extends TextColumn
{
    public const int VISIBLE_CHIPS = 5;

    /** @var array<string, list<string>> */
    private array $labelsByRecord = [];

    /**
     * Page models for every menu on the current table page, keyed by "type:id", so the
     * chips for all visible rows come from one query per page type rather than one per row.
     *
     * @var array<string, Model>|null
     */
    private ?array $pageModelsByLookupKey = null;

    /** @var array<string, true> */
    private array $batchedRecordKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::table.items'))
            ->getStateUsing(function (Navigation $record): array {
                $labels = $this->itemLabels($record);
                $hidden = count($labels) - self::VISIBLE_CHIPS;

                if ($hidden <= 0) {
                    return $labels;
                }

                return [
                    ...array_slice($labels, 0, self::VISIBLE_CHIPS),
                    __('capell-navigation::navigation.items_column.more', ['count' => $hidden]),
                ];
            })
            ->tooltip(function (Navigation $record): ?string {
                $labels = $this->itemLabels($record);

                return count($labels) > self::VISIBLE_CHIPS ? implode(', ', $labels) : null;
            })
            ->badge()
            ->color('gray')
            ->wrap()
            ->toggleable();
    }

    private static function toInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @return list<string>
     */
    private function itemLabels(Navigation $record): array
    {
        $key = $record->getKey();
        $recordKey = is_scalar($key) ? (string) $key : spl_object_hash($record);

        return $this->labelsByRecord[$recordKey] ??= $this->resolveItemLabels($record);
    }

    /**
     * @return list<string>
     */
    private function resolveItemLabels(Navigation $record): array
    {
        $items = collect($record->items ?? []);

        $pageLabelsByLookupKey = collect($this->pageModelsFor($record))
            ->filter(fn (Model $model): bool => ! $model instanceof Pageable
                || $record->site_id === null
                || self::toInt($model->getAttribute('site_id')) === self::toInt($record->site_id))
            ->map(fn (Model $model): ?string => $this->resolveModelLabel($model))
            ->all();

        /** @var array<int, string> $labels */
        $labels = $items
            ->map(
                fn (array $item): string => $item['label']
                    ?? match ($item['type']) {
                        NavigationItemType::Page->value => $pageLabelsByLookupKey[$this->buildLookupKey(
                            (string) ($item['data']['pageable_type'] ?? ''),
                            (int) ($item['data']['pageable_id'] ?? 0),
                        )] ?? null,
                        default => null,
                    }
                ?? __('capell-admin::generic.unknown'),
            )
            ->filter()
            ->values()
            ->all();

        return array_values($labels);
    }

    /**
     * @return array<string, Model>
     */
    private function pageModelsFor(Navigation $record): array
    {
        if ($this->pageModelsByLookupKey === null) {
            $records = $this->getLivewire()->getTableRecords();
            $records = $records instanceof Collection ? $records : collect($records->items());

            $this->pageModelsByLookupKey = $this->keyByLookup(ResolveNavigationItemModelsAction::run(
                $records
                    ->filter(fn (mixed $tableRecord): bool => $tableRecord instanceof Navigation)
                    ->flatMap(function (Navigation $tableRecord): array {
                        $this->batchedRecordKeys[$this->navigationKey($tableRecord)] = true;

                        return collect($tableRecord->items ?? [])->values()->all();
                    })
                    ->all(),
            ));
        }

        if (isset($this->batchedRecordKeys[$this->navigationKey($record)])) {
            return $this->pageModelsByLookupKey;
        }

        return $this->keyByLookup(ResolveNavigationItemModelsAction::run($record->items ?? [], $record->site_id));
    }

    /**
     * @param  iterable<int, Model>  $models
     * @return array<string, Model>
     */
    private function keyByLookup(iterable $models): array
    {
        $keyed = [];

        foreach ($models as $model) {
            $keyed[$this->buildLookupKey($model->getMorphClass(), self::toInt($model->getKey()) ?? 0)] = $model;
        }

        return $keyed;
    }

    private function navigationKey(Model $record): string
    {
        $key = $record->getKey();

        return is_scalar($key) ? (string) $key : spl_object_hash($record);
    }

    private function resolveModelLabel(Model $model): ?string
    {
        $label = $model->getAttribute('name');

        return is_string($label) && $label !== ''
            ? $label
            : null;
    }

    private function buildLookupKey(string $pageableType, int $pageableId): string
    {
        return $pageableType . ':' . $pageableId;
    }
}
