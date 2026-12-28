# Rendering And Sync

Navigation owns editable navigation trees, render models, header render hooks, and page cleanup when URLs or replicated sites change.

## Main Surfaces

| Surface                                  | Use                                                          |
| ---------------------------------------- | ------------------------------------------------------------ |
| `BuildNavigationRenderModelAction`       | Builds the frontend render model.                            |
| `NavigationNamesResolver`                | Resolves navigation names for a site and languages.          |
| `NavigationPageSyncer`                   | Removes permanently deleted pages from navigation items.     |
| `SyncNavigationPageReferencesAction`     | Rebuilds the indexed page-reference rows for one navigation. |
| `RegisterFoundationHeaderNavigationHook` | Adds the foundation header navigation render hook.           |
| `NavigationObserver`                     | Clears frontend navigation cache keys after changes.         |
| `ReplicateSiteNavigationsListener`       | Copies navigation rows when a site is replicated.            |

## Render a Navigation

```php
use Capell\Navigation\Actions\BuildNavigationRenderModelAction;
use Capell\Navigation\Data\NavigationRenderContextData;
use Capell\Navigation\Models\Navigation;

/** @var Navigation $navigation */
$renderModel = BuildNavigationRenderModelAction::run(
    new NavigationRenderContextData(
        navigation: $navigation,
        page: $page,
        site: $site,
        language: $language,
        siteDomain: $siteDomain,
    ),
);
```

Use the action from Blade view models or frontend components. Do not read the JSON column directly in templates.

## Replace Name Resolution

`NavigationNamesResolver` lets host apps control the navigation names available for a site/language pair.

```php
use Capell\Navigation\Contracts\NavigationNamesResolver;

final class DemoNavigationNamesResolver implements NavigationNamesResolver
{
    public function resolve(?int $siteId, array $languageIds): array
    {
        return [
            1 => 'Header',
            2 => 'Footer',
        ];
    }
}

$this->app->singleton(NavigationNamesResolver::class, DemoNavigationNamesResolver::class);
```

Return an array keyed by language ID. Keep names short because they appear in admin selects.

## Sync Pages Out of Navigation Items

```php
use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Contracts\NavigationPageSyncer;

final class DemoNavigationPageSyncer implements NavigationPageSyncer
{
    public function removePageFromAllNavigations(Pageable $page): void
    {
        // Remove references to the page from package-owned navigation payloads.
    }
}
```

The default adapter runs when a page is permanently deleted: it removes the page's items from every menu, including menus in the bin, and drops the page's reference rows. Items under the page move up to its place. When the page was in the bin, visitors did not see them, so they stay hidden until somebody ticks **Visible** in the menu editor. A page moved to the bin keeps its menu items so that restoring the page restores its links; until then the items are skipped when the menu renders.

Bind a replacement only when another package owns the navigation payload shape. Otherwise use the default adapter.

## Page Reference Index

Nested page items are still stored in `navigations.items`, but the page edit panel reads from `navigation_page_references` instead of scanning that JSON column. `SyncNavigationPageReferencesAction` extracts every nested `pageable_type` / `pageable_id` pair and rewrites the indexed rows whenever a navigation is saved. The migration backfills existing navigation records during upgrade.

If a script updates `navigations.items` directly, run the sync action for that navigation afterward:

```php
use Capell\Navigation\Actions\SyncNavigationPageReferencesAction;

SyncNavigationPageReferencesAction::run($navigation);
```

## Cache Notes

Navigation changes clear frontend navigation cache keys through `NavigationObserver`. The shared guest render-model cache is versioned, so a menu, page or page URL change makes every cached entry unreachable on any cache store, with or without tags. If another package caches rendered menus, it should clear those keys when it writes navigation items, or call `BuildNavigationRenderModelAction::flushSharedRenderModelCache()`.

Child items are always rendered in the menu markup, so crawlers and visitors without JavaScript see the whole menu.

## Breadcrumbs

`<x-capell-navigation::breadcrumbs>` renders the active trail of a menu and, when the trail has at least two crumbs with web addresses, a schema.org `BreadcrumbList` in JSON-LD built by `BuildNavigationBreadcrumbListSchemaAction`. It holds only each crumb's public label and absolute URL.
