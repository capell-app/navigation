<?php

declare(strict_types=1);

namespace Capell\Navigation\Support;

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\Navigation\Models\Navigation;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Who may put a page into a menu, move it there or take it out, from the page itself: whoever may change the menu,
 * and whoever may publish the page, in the menus of the page's own site. Rearranging a whole menu stays with
 * NavigationPolicy.
 */
final class PageMenuAccess
{
    public static function allows(?Authenticatable $actor, Navigation $menu, Pageable $page): bool
    {
        if (! $actor instanceof Authenticatable) {
            return false;
        }

        if (Gate::forUser($actor)->allows('update', $menu)) {
            return true;
        }

        return $page instanceof Model
            && $menu->site_id !== null
            && is_numeric($siteId = $page->getAttribute('site_id'))
            && (int) $menu->site_id === (int) $siteId
            && self::publishesOn($actor, (int) $menu->site_id, $page);
    }

    /** The same for a page that is not saved yet, on the menu's site. The saved page is checked again. */
    public static function allowsNewPage(?Authenticatable $actor, Navigation $menu): bool
    {
        return $actor instanceof Authenticatable
            && (Gate::forUser($actor)->allows('update', $menu)
                || ($menu->site_id !== null && self::publishesOn($actor, (int) $menu->site_id)));
    }

    /** Asked on that site, because a person can be an Editor on one site and an Author on the next. */
    private static function publishesOn(Authenticatable $actor, int $siteId, ?Model $page = null): bool
    {
        return PermissionTeamContext::run($siteId, static function () use ($actor, $siteId, $page): bool {
            try {
                return SiteAccess::forActor($actor)->canSiteId($siteId)
                    && resolve(UserAccess::class)->hasPermission($actor, CapellPermission::PublishPage->name())
                    && (! $page instanceof Model || PublishAbility::allows($actor, $page));
            } catch (PermissionDoesNotExist) {
                return false;
            }
        }, $actor instanceof Model ? $actor : null);
    }
}
