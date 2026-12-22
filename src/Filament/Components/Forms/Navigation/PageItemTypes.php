<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Forms\Navigation;

use Capell\Admin\Filament\Components\Forms\OptionMorphToSelectType;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The page types a menu item can point to, offering each record by its plain name. Names are
 * written by editors, so the picker must never be allowed to render them as HTML.
 */
final class PageItemTypes
{
    /**
     * @param  Closure(Get): ?int  $siteId
     * @return array<int, OptionMorphToSelectType>
     */
    public static function make(Closure $siteId): array
    {
        return collect(CapellCore::getPageVariations())
            ->map(fn (PageVariationData $page): OptionMorphToSelectType => self::type($page, $siteId))
            ->values()
            ->all();
    }

    /**
     * @param  Closure(Get): ?int  $siteId
     */
    private static function type(PageVariationData $page, Closure $siteId): OptionMorphToSelectType
    {
        $title = $page->titleAttribute ?? 'name';

        /** @return Builder<Model> */
        $query = static function (Get $get) use ($page, $siteId): Builder {
            $site = $siteId($get);

            return SiteAccess::current()->query($page->model)
                ->when($site !== null, fn (Builder $query): Builder => $query->where('site_id', $site));
        };

        /**
         * @param  Builder<Model>  $builder
         * @return array<int|string, string>
         */
        $names = static fn (Builder $builder, Select $component): array => $builder
            ->orderBy($title)
            ->limit($component->getOptionsLimit())
            ->pluck($title, $builder->getModel()->getKeyName())
            ->map(static fn (mixed $name): string => is_scalar($name) ? (string) $name : '')
            ->all();

        return OptionMorphToSelectType::make($page->name)
            ->label((string) str($page->name)->replace(['_', '-'], ' ')->ucfirst())
            ->getOptionsUsing(static fn (Select $component, Get $get): array => $names($query($get), $component))
            ->getSearchResultsUsing(static fn (Select $component, Get $get, string $search): array => $names(
                $query($get)->whereLike($title, sprintf('%%%s%%', $search)),
                $component,
            ))
            ->getOptionLabelUsing(static function (Get $get, int|string|null $value) use ($query, $title): ?string {
                if (! is_numeric($value)) {
                    return null;
                }

                $builder = $query($get);
                $name = $builder->where($builder->getModel()->getKeyName(), $value)->value($title);

                return is_string($name) ? $name : null;
            });
    }
}
