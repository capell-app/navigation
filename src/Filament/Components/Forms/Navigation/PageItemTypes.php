<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Forms\Navigation;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Language;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Navigation\Support\PageInLanguage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;

/**
 * The pages a menu item can point to, each offered by its name, its address and whether it is
 * still a draft. Names are written by editors, so the picker must never render them as HTML.
 */
final readonly class PageItemTypes
{
    private const string KindSeparator = ':';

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
                $page->name => self::kindName($page->name),
            ])
            ->all();
    }

    /**
     * The kind and the id of something the search found outside the chosen kind.
     *
     * @return array{string, int}|null
     */
    public static function foundInOtherKind(mixed $value): ?array
    {
        if (! is_string($value) || ! str_contains($value, self::KindSeparator)) {
            return null;
        }

        [$kind, $id] = explode(self::KindSeparator, $value, 2);

        return array_key_exists($kind, self::kinds()) && ctype_digit($id) ? [$kind, (int) $id] : null;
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

    /**
     * What a search finds: first the chosen kind, then the others, each of those with its kind behind its name.
     *
     * @return array<int|string, string>
     */
    public function search(?string $kind, int $limit, string $search): array
    {
        $found = $this->options($kind, $limit, $search);

        foreach (self::kinds() as $otherKind => $kindName) {
            if ($otherKind === $kind) {
                continue;
            }

            foreach ($this->options($otherKind, max(0, $limit - count($found)), $search) as $id => $name) {
                $found[$otherKind . self::KindSeparator . $id] = $name . ' · ' . $kindName;
            }
        }

        return $found;
    }

    public function label(?string $kind, mixed $id): ?string
    {
        [$kind, $id] = self::foundInOtherKind($id) ?? [$kind, $id];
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

        $page = $this->query($variation)->whereKey((int) $id)->first();
        $language = $this->languageId === null ? null : Language::query()->find($this->languageId);

        if ($page instanceof Pageable && $language instanceof Language) {
            PageInLanguage::apply($page, $language);
        }

        return $page;
    }

    /** The word for a kind, in the language of the panel where there is one. */
    private static function kindName(string $kind): string
    {
        $key = 'capell-navigation::generic.item_kinds.' . $kind;

        return Lang::has($key) ? (string) __($key) : (string) str($kind)->replace(['_', '-'], ' ')->ucfirst();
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
