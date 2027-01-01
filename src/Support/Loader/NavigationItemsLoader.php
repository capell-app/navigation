<?php

declare(strict_types=1);

namespace Capell\Navigation\Support\Loader;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\Navigation\Actions\ResolvePublicNavigationPagesAction;
use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Enums\NavigationItemActiveMode;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Enums\NavigationItemVisibility;
use Capell\Navigation\Models\Navigation;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelData\DataCollection;

class NavigationItemsLoader
{
    private const string REQUEST_PAGE_CACHE_KEY = 'capell.navigation.pages_by_morph_key';

    private const string REQUEST_CURRENT_PAGE_PUBLISHED_KEY = 'capell.navigation.current_page_published';

    /** @var array<string, array<string, Model&Pageable<Model>>> */
    protected static array $pagesByMorphKeyCache = [];

    /** @var array<string, bool> */
    protected static array $currentPagePublishedCache = [];

    /**
     * @param  Model&Pageable<Model>  $page
     */
    public function __construct(
        public Navigation $navigation,
        public Pageable $page,
        public Site $site,
        public Language $language,
        public SiteDomain $siteDomain,
    ) {}

    public static function flushPageCache(): void
    {
        self::$pagesByMorphKeyCache = [];
        self::$currentPagePublishedCache = [];

        if (app()->bound('request')) {
            request()->attributes->remove(self::REQUEST_PAGE_CACHE_KEY);
            request()->attributes->remove(self::REQUEST_CURRENT_PAGE_PUBLISHED_KEY);
        }
    }

    /**
     * @return Collection<int, NavigationItemData>
     */
    public function load(): Collection
    {
        $items = $this->fetchMenuItems();

        if ($items->isNotEmpty()) {
            $this->activeMenuItems($items);
        }

        return $items;
    }

    /**
     * @param  Collection<int, NavigationItemData>  $items
     */
    public function activeMenuItems(Collection $items): bool
    {
        $hasActive = false;

        /** @var PageUrl|null $currentPageUrl */
        $currentPageUrl = $this->page->getRelationValue('pageUrl');
        $currentUrl = $currentPageUrl === null ? '' : ($currentPageUrl->full_url ?? '');

        foreach ($items as $item) {
            $active = false;

            switch ($item->type) {
                case NavigationItemType::Link:
                case NavigationItemType::ExternalLink:
                    if (! isset($item->data['url'])) {
                        continue 2;
                    }

                    if ($item->data['url'] === '') {
                        continue 2;
                    }

                    if ($item->data['url'][0] !== '/') {
                        continue 2;
                    }

                    $domainUrl = $this->siteDomain->url;

                    if (! is_string($domainUrl)) {
                        continue 2;
                    }

                    $url = $domainUrl . $item->data['url'];

                    $url = $url !== '/' ? ltrim($url, '/') : $url;

                    $active = $this->urlMatches($currentUrl, $url, $this->activeMode($item));
                    break;

                case NavigationItemType::Page:
                    $pageableReference = $this->extractPageableReference([
                        'data' => $item->data,
                        'type' => $item->type,
                    ]);

                    $active = $pageableReference !== null
                        && $pageableReference['pageable_id'] === (int) $this->page->getKey()
                        && $pageableReference['pageable_type'] === $this->page->getMorphClass();

                    if (! $active && isset($item->data['url']) && is_string($item->data['url'])) {
                        $active = $this->urlMatches($currentUrl, $item->data['url'], $this->activeMode($item));
                    }

                    break;
            }

            if ($active) {
                $hasActive = true;
                $item->active = true;
            }

            $children = collect($item->children?->all() ?? []);

            if ($children->isNotEmpty()) {
                $activeChild = $this->activeMenuItems($children);

                if ($activeChild) {
                    $hasActive = true;
                    $item->active = true;
                }
            }
        }

        return $hasActive;
    }

    /**
     * @return Collection<int, NavigationItemData>
     */
    public function fetchMenuItems(): Collection
    {
        $items = $this->visibleMenuItems(collect($this->navigationItems()));

        if ($items->isEmpty()) {
            return collect();
        }

        // Cast to Illuminate\Support\Collection explicitly
        $pageableIdsByType = $this->extractMenuItemsPagesByType(new Collection($items->all()));

        $pagesByMorphKey = $this->getPagesByMorphKey($pageableIdsByType);
        $autoChildrenByMorphKey = $this->autoChildrenByMorphKey(new Collection($items->all()));

        // Cast to Illuminate\Support\Collection explicitly
        $result = $this->menuItemPageSetup($this->navigation, new Collection($items->all()), $pagesByMorphKey, $autoChildrenByMorphKey);

        /** @var DataCollection<int, NavigationItemData> $navigationItems */
        $navigationItems = NavigationItemData::collect(array_values($result->all()), DataCollection::class);

        return collect($navigationItems->all());
    }

    /**
     * @param  Collection<int, NavigationItemData>  $items
     * @param  array<string, Model&Pageable<Model>>  $pagesByMorphKey
     * @param  array<string, Collection<int, Model&Pageable<Model>>>  $autoChildrenByMorphKey
     * @return DataCollection<int|string, NavigationItemData>
     */
    protected function menuItemPageSetup(Navigation $navigation, Collection $items, array $pagesByMorphKey, array $autoChildrenByMorphKey = []): DataCollection
    {
        $result = [];

        $items->each(function (NavigationItemData $item) use (&$result, $navigation, $pagesByMorphKey, $autoChildrenByMorphKey): void {
            $menuItem = [
                'label' => $item->label,
                'type' => $item->type,
                'data' => $item->data,
                'children' => $item->children,
                'is_visible' => $item->is_visible,
                'key' => $item->key,
            ];

            $children = collect($item->children?->all() ?? []);

            // Cast to Illuminate\Support\Collection explicitly
            if ($children->isNotEmpty()) {
                $menuItem['children'] = $this->menuItemPageSetup($navigation, new Collection($children->all()), $pagesByMorphKey, $autoChildrenByMorphKey);
            } elseif ($this->wantsAutoChildren($item)) {
                $pageableReference = $this->extractPageableReference([
                    'data' => $item->data,
                    'type' => $item->type,
                ]);

                $autoChildren = $pageableReference === null
                    ? null
                    : ($autoChildrenByMorphKey[$this->buildMorphLookupKey($pageableReference['pageable_type'], $pageableReference['pageable_id'])] ?? null);

                if ($autoChildren instanceof Collection && $autoChildren->isNotEmpty()) {
                    $menuItem['children'] = NavigationItemData::fromPages($autoChildren);
                }
            }

            if ($item->type === NavigationItemType::Page) {
                $pageableReference = $this->extractPageableReference([
                    'data' => $item->data,
                    'type' => $item->type,
                ]);

                if ($pageableReference === null) {
                    return;
                }

                $lookupKey = $this->buildMorphLookupKey(
                    $pageableReference['pageable_type'],
                    $pageableReference['pageable_id'],
                );

                /** @var ?Pageable $page */
                $page = $pagesByMorphKey[$lookupKey] ?? null;

                if (! $page instanceof Pageable) {
                    return;
                }

                if (blank($item->label)) {
                    // The name of a page is for the people who edit the site. Without a title in this language it is not in the menu.
                    if (blank($page->translation?->label)) {
                        return;
                    }

                    $menuItem['label'] = $page->translation->label;
                }

                /** @var PageUrl|null $pageUrl */
                $pageUrl = $page->getRelationValue('pageUrl');
                $menuItem['data']['url'] = $pageUrl === null ? '#' : ($pageUrl->full_url ?? '#');
            }

            $result[] = new NavigationItemData(...$menuItem);
        });

        return NavigationItemData::collect($result, DataCollection::class);
    }

    protected function urlMatches(string $currentUrl, string $menuUrl, NavigationItemActiveMode $activeMode = NavigationItemActiveMode::Exact): bool
    {
        // Normalize both URLs for comparison
        $normalizedCurrent = trim($currentUrl, '/');
        $normalizedMenu = trim($menuUrl, '/');

        if ($normalizedCurrent === $normalizedMenu) {
            return true;
        }

        return $activeMode === NavigationItemActiveMode::StartsWith
            && $normalizedMenu !== ''
            && str_starts_with($normalizedCurrent . '/', $normalizedMenu . '/');
    }

    /**
     * @param  Collection<int, NavigationItemData>  $items
     * @return Collection<int, NavigationItemData>
     */
    protected function visibleMenuItems(Collection $items): Collection
    {
        return $items
            ->filter(fn (NavigationItemData $item): bool => $item->is_visible && $this->passesVisibilityCondition($item))
            ->map(function (NavigationItemData $item): NavigationItemData {
                // The saved items are shared with the cached Navigation, so filter a copy rather than the original.
                $item = clone $item;
                $children = $this->visibleMenuItems(collect($item->children?->all() ?? []));

                $item->children = NavigationItemData::collect($children->all(), DataCollection::class);

                return $item;
            })
            ->values();
    }

    /**
     * @param  Collection<int, NavigationItemData>  $items
     * @return array<string, array<int, int>>
     */
    protected function extractMenuItemsPagesByType(Collection $items): array
    {
        $pageableIdsByType = [];

        foreach ($items as $item) {
            $pageableReference = $this->extractPageableReference([
                'data' => $item->data,
                'type' => $item->type,
            ]);

            if ($item->type === NavigationItemType::Page && $pageableReference !== null) {
                $pageableType = $pageableReference['pageable_type'];
                $pageableId = $pageableReference['pageable_id'];

                $pageableIdsByType[$pageableType] ??= [];

                if (! in_array($pageableId, $pageableIdsByType[$pageableType], true)) {
                    $pageableIdsByType[$pageableType][] = $pageableId;
                }
            }

            $children = collect($item->children?->all() ?? []);

            if ($children->isNotEmpty()) {
                $nestedPageableIdsByType = $this->extractMenuItemsPagesByType($children);

                foreach ($nestedPageableIdsByType as $pageableType => $nestedPageableIds) {
                    $pageableIdsByType[$pageableType] ??= [];

                    foreach ($nestedPageableIds as $nestedPageableId) {
                        if (! in_array($nestedPageableId, $pageableIdsByType[$pageableType], true)) {
                            $pageableIdsByType[$pageableType][] = $nestedPageableId;
                        }
                    }
                }
            }
        }

        return $pageableIdsByType;
    }

    /**
     * @param  array<string, array<int, int>>  $pageableIdsByType
     * @return array<string, Model&Pageable<Model>>
     */
    protected function getPagesByMorphKey(array $pageableIdsByType): array
    {
        $pagesByMorphKey = $this->publishedCurrentPageByMorphKey();

        foreach ($pageableIdsByType as $pageableType => $pageableIds) {
            if ($pageableIds === []) {
                continue;
            }

            $cacheKey = implode(':', [
                $pageableType,
                $this->language->getKey(),
                $this->siteDomain->getKey(),
                implode(',', $pageableIds),
            ]);

            $cachedPages = $this->cachedPagesByMorphKey($cacheKey);

            if ($cachedPages !== null) {
                $pagesByMorphKey = [
                    ...$pagesByMorphKey,
                    ...$cachedPages,
                ];

                continue;
            }

            $modelClass = Relation::getMorphedModel($pageableType) ?? $pageableType;
            if (! is_string($modelClass)) {
                continue;
            }

            if (! is_subclass_of($modelClass, Model::class)) {
                continue;
            }

            if (! is_subclass_of($modelClass, Pageable::class)) {
                continue;
            }

            /** @var class-string<Model&Pageable<Model>> $modelClass */
            $pages = ResolvePublicNavigationPagesAction::run($modelClass, array_values($pageableIds), $this->site->id, $this->language);
            $siteDomainsByScope = $this->siteDomainsByScope($pages);

            /** @var array<string, Model&Pageable<Model>> $cachedPages */
            $cachedPages = [];

            foreach ($pages as $page) {
                $pageUrl = $page->pageUrl;
                if ($pageUrl !== null) {
                    if (
                        $pageUrl->site_id === $this->siteDomain->site_id
                        && $pageUrl->language_id === $this->siteDomain->language_id
                    ) {
                        $pageUrl->setRelation('siteDomain', $this->siteDomain);
                    } else {
                        $pageUrl->setRelation(
                            'siteDomain',
                            $siteDomainsByScope[$this->siteDomainScopeKey((int) $pageUrl->site_id, (int) $pageUrl->language_id)] ?? null,
                        );
                    }
                }

                $lookupKey = $this->buildMorphLookupKey($pageableType, (int) $page->getKey());

                $pagesByMorphKey[$lookupKey] = $page;
                $cachedPages[$lookupKey] = $page;
            }

            $this->putCachedPagesByMorphKey($cacheKey, $cachedPages);
        }

        return $pagesByMorphKey;
    }

    /**
     * Loads the children of every auto-children item in one listing per page model, whatever page type the
     * visitor is currently on, instead of one listing per menu item.
     *
     * @param  Collection<int, NavigationItemData>  $items
     * @return array<string, Collection<int, Model&Pageable<Model>>>
     */
    protected function autoChildrenByMorphKey(Collection $items): array
    {
        $parentIdsByType = $this->autoChildrenParentIdsByType($items);
        $childrenByMorphKey = [];

        foreach ($parentIdsByType as $pageableType => $parentIds) {
            $modelClass = Relation::getMorphedModel($pageableType) ?? $pageableType;

            if (! is_string($modelClass) || ! is_a($modelClass, Page::class, true)) {
                continue;
            }

            foreach ($this->childrenByParentId($pageableType, $parentIds) as $parentId => $children) {
                $childrenByMorphKey[$this->buildMorphLookupKey($pageableType, $parentId)] = $children;
            }
        }

        return $childrenByMorphKey;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{pageable_id:int, pageable_type:non-empty-string}|null
     */
    protected function extractPageableReference(array $item): ?array
    {
        $pageableId = $item['data']['pageable_id'] ?? null;
        $pageableType = $item['data']['pageable_type'] ?? null;

        if (! is_numeric($pageableId) || ! is_string($pageableType) || $pageableType === '') {
            return null;
        }

        return [
            'pageable_id' => (int) $pageableId,
            'pageable_type' => $pageableType,
        ];
    }

    protected function buildMorphLookupKey(string $pageableType, int $pageableId): string
    {
        return $pageableType . ':' . $pageableId;
    }

    /**
     * One list for each level of the menu. Every page in it has been through the access check of a list; a page
     * read through the relation of its parent has not, and is one more query.
     *
     * @param  non-empty-string  $pageableType
     * @param  list<int>  $parentIds
     * @return array<int, Collection<int, Model&Pageable<Model>>>
     */
    private function childrenByParentId(string $pageableType, array $parentIds): array
    {
        sort($parentIds);

        $children = PageLoader::list(new PageListingRequestData(
            language: $this->language,
            site: $this->site,
            ordering: PageOrderEnum::Default,
            cacheKeySuffix: 'parents-' . hash('xxh128', implode(',', $parentIds)),
            morphModel: $pageableType,
            modifyQuery: function (BuilderContract $query) use ($parentIds): void {
                $query->whereIn('parent_id', $parentIds);
            },
        ));

        if ($children->isEmpty()) {
            return [];
        }

        $below = $this->childrenByParentId($pageableType, array_values(array_map(intval(...), $children->modelKeys())));
        $childrenByParentId = [];

        foreach ($children as $child) {
            $childId = $child->getKey();
            $parentId = $child->getAttribute('parent_id');

            if (! is_numeric($childId) || ! is_numeric($parentId)) {
                continue;
            }

            $child->setRelation('children', new EloquentCollection($below[(int) $childId] ?? []));
            $childrenByParentId[(int) $parentId] ??= collect();
            $childrenByParentId[(int) $parentId]->push($child);
        }

        return $childrenByParentId;
    }

    /**
     * @param  Collection<int, NavigationItemData>  $items
     * @return array<non-empty-string, list<int>>
     */
    private function autoChildrenParentIdsByType(Collection $items): array
    {
        $parentIdsByType = [];

        foreach ($items as $item) {
            /** @var Collection<int, NavigationItemData> $children */
            $children = new Collection($item->children?->all() ?? []);

            if ($children->isNotEmpty()) {
                foreach ($this->autoChildrenParentIdsByType($children) as $pageableType => $parentIds) {
                    $parentIdsByType[$pageableType] = array_values(array_unique([...($parentIdsByType[$pageableType] ?? []), ...$parentIds]));
                }

                continue;
            }

            if (! $this->wantsAutoChildren($item)) {
                continue;
            }

            $pageableReference = $this->extractPageableReference([
                'data' => $item->data,
                'type' => $item->type,
            ]);

            if ($pageableReference === null) {
                continue;
            }

            $parentIdsByType[$pageableReference['pageable_type']] ??= [];

            if (! in_array($pageableReference['pageable_id'], $parentIdsByType[$pageableReference['pageable_type']], true)) {
                $parentIdsByType[$pageableReference['pageable_type']][] = $pageableReference['pageable_id'];
            }
        }

        return $parentIdsByType;
    }

    private function wantsAutoChildren(NavigationItemData $item): bool
    {
        return ($item->data['auto_children'] ?? false) === true;
    }

    /**
     * The page being rendered is reused without a second lookup, but only while it is itself published: a
     * scheduled or draft page (for example one answered by a not-found fallback) must not leak into the menu.
     *
     * @return array<string, Model&Pageable<Model>>
     */
    private function publishedCurrentPageByMorphKey(): array
    {
        $currentPage = $this->page;

        if (! $currentPage instanceof Model) {
            return [];
        }

        $morphKey = $this->buildMorphLookupKey($currentPage->getMorphClass(), (int) $currentPage->getKey());

        if (! $this->currentPageIsPublished($currentPage, $morphKey)) {
            return [];
        }

        return [$morphKey => $currentPage];
    }

    /**
     * Every menu on a page asks the same question about the same page, so answer it once per request.
     */
    private function currentPageIsPublished(Model $currentPage, string $morphKey): bool
    {
        $request = $this->currentRequest();
        $cache = $request instanceof Request
            ? $request->attributes->get(self::REQUEST_CURRENT_PAGE_PUBLISHED_KEY, [])
            : self::$currentPagePublishedCache;
        $cache = is_array($cache) ? $cache : [];

        if (is_bool($cache[$morphKey] ?? null)) {
            return $cache[$morphKey];
        }

        $published = $currentPage::query()->whereKey($currentPage->getKey())->publishedDate()->exists();
        $cache[$morphKey] = $published;

        if ($request instanceof Request) {
            $request->attributes->set(self::REQUEST_CURRENT_PAGE_PUBLISHED_KEY, $cache);
        } else {
            self::$currentPagePublishedCache[$morphKey] = $published;
        }

        return $published;
    }

    /**
     * @return array<string, Model&Pageable<Model>>|null
     */
    private function cachedPagesByMorphKey(string $cacheKey): ?array
    {
        $request = $this->currentRequest();

        if (! $request instanceof Request) {
            return self::$pagesByMorphKeyCache[$cacheKey] ?? null;
        }

        $cache = $this->requestPageCache($request);

        return $cache[$cacheKey] ?? null;
    }

    /**
     * @param  array<string, Model&Pageable<Model>>  $pages
     */
    private function putCachedPagesByMorphKey(string $cacheKey, array $pages): void
    {
        $request = $this->currentRequest();

        if (! $request instanceof Request) {
            self::$pagesByMorphKeyCache[$cacheKey] = $pages;

            return;
        }

        $cache = $this->requestPageCache($request);
        $cache[$cacheKey] = $pages;
        $request->attributes->set(self::REQUEST_PAGE_CACHE_KEY, $cache);
    }

    /**
     * @return array<string, array<string, Model&Pageable<Model>>>
     */
    private function requestPageCache(Request $request): array
    {
        $cache = $request->attributes->get(self::REQUEST_PAGE_CACHE_KEY, []);

        if (! is_array($cache)) {
            return [];
        }

        $typedCache = [];

        foreach ($cache as $cacheKey => $pages) {
            if (! is_string($cacheKey) || ! is_array($pages)) {
                continue;
            }

            $typedPages = [];

            foreach ($pages as $morphKey => $page) {
                if (is_string($morphKey) && $page instanceof Model && $page instanceof Pageable) {
                    $typedPages[$morphKey] = $page;
                }
            }

            $typedCache[$cacheKey] = $typedPages;
        }

        return $typedCache;
    }

    private function currentRequest(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();

        return $request instanceof Request ? $request : null;
    }

    private function activeMode(NavigationItemData $item): NavigationItemActiveMode
    {
        $mode = $item->data['active_mode'] ?? NavigationItemActiveMode::Exact->value;

        return is_string($mode)
            ? NavigationItemActiveMode::tryFrom($mode) ?? NavigationItemActiveMode::Exact
            : NavigationItemActiveMode::Exact;
    }

    private function passesVisibilityCondition(NavigationItemData $item): bool
    {
        $visibility = $this->visibility($item);

        return match ($visibility) {
            NavigationItemVisibility::Everyone => true,
            NavigationItemVisibility::Guests => Auth::guest(),
            NavigationItemVisibility::Authenticated => Auth::check(),
            NavigationItemVisibility::Ability => $this->passesAbilityCondition($item),
            NavigationItemVisibility::Role => $this->passesRoleCondition($item),
        };
    }

    private function visibility(NavigationItemData $item): NavigationItemVisibility
    {
        $visibility = $item->data['visibility'] ?? NavigationItemVisibility::Everyone->value;

        return is_string($visibility)
            ? NavigationItemVisibility::tryFrom($visibility) ?? NavigationItemVisibility::Everyone
            : NavigationItemVisibility::Everyone;
    }

    private function passesAbilityCondition(NavigationItemData $item): bool
    {
        $ability = $item->data['ability'] ?? null;

        return is_string($ability)
            && $ability !== ''
            && Gate::allows($ability);
    }

    private function passesRoleCondition(NavigationItemData $item): bool
    {
        $role = $item->data['role'] ?? null;
        $user = Auth::user();

        return is_string($role)
            && $role !== ''
            && is_object($user)
            && method_exists($user, 'hasRole')
            && (config('permission.teams')
                ? method_exists($user, 'hasRoleForSite') && $user->hasRoleForSite($this->site, $role) === true
                : $user->hasRole($role) === true);
    }

    /**
     * @param  Collection<int, Model&Pageable<Model>>  $pages
     * @return array<string, SiteDomain>
     */
    private function siteDomainsByScope(Collection $pages): array
    {
        $scopes = [];

        foreach ($pages as $page) {
            if (! $page instanceof Pageable) {
                continue;
            }

            $pageUrl = $page->pageUrl;
            if ($pageUrl === null) {
                continue;
            }

            $siteId = $pageUrl->site_id;
            $languageId = $pageUrl->language_id;
            if (! is_numeric($siteId)) {
                continue;
            }

            if (! is_numeric($languageId)) {
                continue;
            }

            $scopeKey = $this->siteDomainScopeKey((int) $siteId, (int) $languageId);
            $scopes[$scopeKey] = [(int) $siteId, (int) $languageId];
        }

        if ($scopes === []) {
            return [];
        }

        $siteIds = array_values(array_unique(array_column($scopes, 0)));
        $languageIds = array_values(array_unique(array_column($scopes, 1)));

        return SiteDomain::query()
            ->whereIn('site_id', $siteIds)
            ->whereIn('language_id', $languageIds)
            ->get()
            ->mapWithKeys(fn (SiteDomain $siteDomain): array => [
                $this->siteDomainScopeKey((int) $siteDomain->site_id, (int) $siteDomain->language_id) => $siteDomain,
            ])
            ->all();
    }

    private function siteDomainScopeKey(int $siteId, int $languageId): string
    {
        return $siteId . ':' . $languageId;
    }

    /**
     * @return list<NavigationItemData>
     */
    private function navigationItems(): array
    {
        $items = $this->navigation->items;

        if ($items instanceof DataCollection) {
            /** @var list<NavigationItemData> $navigationItems */
            $navigationItems = array_values($items->all());

            return $navigationItems;
        }

        if (is_array($items)) {
            $dataCollection = NavigationItemData::collect($items, DataCollection::class);

            /** @var list<NavigationItemData> $navigationItems */
            $navigationItems = array_values($dataCollection->all());

            return $navigationItems;
        }

        return [];
    }
}
