<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Forms\Navigation;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The pages a menu item can point to, each offered by its name, its address and whether it is
 * still a draft. Names are written by editors, so the picker must never render them as HTML.
 */
final readonly class PageItemTypes
{
    public function __construct(
        private ?int $siteId = null,
        private ?int $languageId = null,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return collect(CapellCore::getPageVariations())
            ->mapWithKeys(fn (PageVariationData $page): array => [
                $page->name => (string) str($page->name)->replace(['_', '-'], ' ')->ucfirst(),
            ])
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    public function options(?string $kind, int $limit, string $search = ''): array
    {
        $variation = $this->variation($kind);

        if (! $variation instanceof PageVariationData) {
            return [];
        }

        $title = $variation->titleAttribute ?? 'name';
        $options = [];

        $pages = $this->query($variation)
            ->when($search !== '', fn (Builder $query): Builder => $query->whereLike($title, sprintf('%%%s%%', $search)))
            ->with($this->siteId === null ? ['pageUrls', 'site'] : ['pageUrls'])
            ->orderBy($title)
            ->limit($limit)
            ->get();

        foreach ($pages as $page) {
            $key = $page->getKey();

            if (is_int($key) || is_string($key)) {
                $options[$key] = $this->option($page, $title);
            }
        }

        return $options;
    }

    public function label(?string $kind, mixed $id): ?string
    {
        $page = $this->find($kind, $id);

        return $page instanceof Model
            ? $this->option($page, $this->variation($kind)->titleAttribute ?? 'name')
            : null;
    }

    /**
     * What the menu calls the page when its item has no name of its own.
     */
    public function menuName(?string $kind, mixed $id): ?string
    {
        $page = $this->find($kind, $id);

        return $page instanceof Pageable ? ($page->translation->label ?? $page->name) : null;
    }

    /**
     * True when the item only repeats what its page is called.
     */
    public function namesPage(string $label, ?string $kind, mixed $id): bool
    {
        $page = $this->find($kind, $id);

        return $page instanceof Pageable && in_array($label, [$page->translation?->label, $page->name], true);
    }

    public function find(?string $kind, mixed $id): ?Model
    {
        $variation = $this->variation($kind);

        if (! $variation instanceof PageVariationData || ! is_numeric($id)) {
            return null;
        }

        return $this->query($variation)->whereKey((int) $id)->first();
    }

    private function variation(?string $kind): ?PageVariationData
    {
        return collect(CapellCore::getPageVariations())
            ->first(fn (PageVariationData $page): bool => $page->name === $kind);
    }

    /**
     * @return Builder<Model>
     */
    private function query(PageVariationData $page): Builder
    {
        return SiteAccess::current()->query($page->model)
            ->when($this->siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $this->siteId));
    }

    private function option(Model $page, string $title): string
    {
        $name = $page->getAttribute($title);
        $parts = [is_scalar($name) ? (string) $name : ''];

        if ($page instanceof Pageable) {
            $urls = $page->pageUrls;
            $parts[] = ($urls->firstWhere('language_id', $this->languageId) ?? $urls->first())?->url;

            if ($this->siteId === null) {
                $parts[] = $page->site?->name;
            }
        }

        if ($page instanceof Publishable && $page->publishVisibilityState() === PublishVisibilityStateEnum::draft) {
            $parts[] = __('capell-navigation::generic.item_page_draft');
        }

        return implode(' · ', array_filter($parts, filled(...)));
    }
}
