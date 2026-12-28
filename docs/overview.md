# Navigation

<!-- prettier-ignore-start -->

Editors can arrange a site's header and footer menus by dragging items into place and nesting them under a parent. Each item has a type, such as a page, a link or a heading. A parent can open as a dropdown or as a wide menu with several columns.

Every menu belongs to a site and can be set to a language, so the Welsh header can differ from the English one. If no menu exists for a language, the menu with no language set is used. Main, Footer and Sub-footer come with the setup command, which gives each site that has a home page its starting menus. You can add menus under your own names.

Every item can be shown to everyone, to guests, to signed-in visitors or to a role. Anyone who has the address can still open the page, because this hides only the link. The Foundation theme shows all three built-in menus, and a custom menu shows only where a theme or a layout widget asks for it by name.

Menus can be published at once or on a date you choose. Copying a site copies its menus and points the copies at the copied pages. When you edit a menu, a preview lists the pages and sites that can show it before you save.

## What it does for you

Navigation is how you build the menus visitors use to move around a site. Create a menu for a particular site and language, choose the menu key that the theme renders, then add and arrange its items in the menu editor.

## Initial setup

Install the package and run its migrations before creating menus. An integrator can then run `capell:navigation-setup`; use `--sites="Site name,Another site"` to limit setup to named sites. Setup creates the **Main**, **Footer**, and **Sub-footer** menus that a selected site does not have yet, and leaves the ones it has as they are. It skips a site that does not yet have a home page, so create the site home page first and rerun setup if needed.

## Create a menu

Go to **Website > Menus** or open the **Menus** list on a site. Press **New Menu**, choose what the menu is for, and check its name, site and language. The menu then opens so that you can add its items. **Main menu**, **Footer menu** and **Sub-footer menu** are the places a theme shows a menu; choose **Custom menu** only when your developer gave you a key.

A key can be used only once for the same site and language. Use a language-specific menu when its labels or structure differ; a menu without a language acts as a fallback. At render time, Capell prefers an eligible menu for the current site over a global menu. A language-specific match is used when available.

Use the list filters to find menus by site, language, or key. Site-scoped admins see global menus and menus for their assigned sites, not menus belonging to other sites.

## Build menu items

In the **Items** tab, press **Add menu item**, choose the page and press **Add**. The name follows the page until you type another. Each page is listed with its address, and a draft says **Draft**.

To link to something else, press **Type an address instead** and give the address and a name.

Everything else is behind **More options**, which opens by itself when something in it has been set:

- **Type**: a page, a link, an external link, or a heading that groups the items below it.
- **Kind of page**: shown when another extension adds a kind, such as articles.
- **Auto children**: turn it on only when child pages should supply the submenu.
- Where the link opens, who sees it, its icon and how its dropdown looks.

Editing an item shows the same two fields. Saving keeps every option you did not change.

Drag items to reorder them or nest them below another item. A parent item can use a standard dropdown or a mega-menu layout; mega menus also expose column, panel-heading, description, and optional panel-link fields.

The **Navigation** tab on a page shows the menus that currently reference that page and links back to their editors. Page items resolve their public URL from the selected page, so changing a page URL does not require replacing the menu item.

## Control who sees an item

Each item can be visible to everyone, guests, authenticated visitors, a named ability, or a role. Use the latter two only when the site's access rules already define that ability or role. You can also set the active-link matching mode and the `rel` attribute for a link.

Item visibility only controls whether the link is rendered. It does not protect the destination: enforce authentication, roles, or abilities on the target route or content as well.

## Publish and retire a menu

Use the publish controls to publish immediately, schedule a future **Visible from** time, or set **Visible until**. Pending and expired menus are excluded when the frontend resolves a menu. These dates are checked when the menu is requested, so no scheduler task is needed for a menu to start or stop rendering.

Saving, deleting, or restoring a menu invalidates its frontend caches. Page URL changes also invalidate affected navigation render data, so a successful save should not need a manual cache clear.

## Copy, delete, and recover

When cloning a site, enable **Copy navigations** if its menus should be copied. Page items are remapped when the corresponding pages are copied; review the cloned menus when pages were not copied or were replaced through a different workflow.

A normal delete is recoverable through the trashed filter and **Restore** action, and frees the menu's key so a replacement can be created; a menu cannot be restored while another live menu uses its key for the same site and language. **Force delete** is permanent. A theme header, footer or layout that shows a deleted menu renders without it. Permanently deleting a page removes its items from every menu; a page in the bin keeps its items, which are hidden until the page is restored. Site-scoped admins can view global menus but only global admins can update, delete, restore, or force-delete them; the corresponding Navigation permissions are still required for each action.

## Good to know

- Page links follow the selected page record; external links are validated as safe URLs.
- The theme decides how a menu key is rendered. If a custom theme does not show a menu, confirm it asks for the same key before changing the menu content.
- The editor also has optional component/component-item fields for a theme-specific navigation renderer; leave them unchanged unless your developer has supplied the component names.

---

For how to use Navigation, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
