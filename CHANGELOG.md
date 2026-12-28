# Changelog

All notable changes to `capell-app/navigation` will be documented in this file.

## Unreleased

- **Build from published pages** puts the pages in the menu in their own order. Before, two pages could come out the wrong way round.
- Running setup again keeps the menus that are there. It put a link to the home page or the sitemap back that somebody had removed.
- The menus a page is in have a tab of their own in the page editor, **Menus**, with one line for each menu and the page's place in it. They stood in the sidebar under **In menus**. The tab shows to people who may see menus. With an earlier Capell Admin it is a section of the **Advanced** tab.
- **Add to menu** asks where: at the start, at the end, or after or inside any item, at every level. A line shows the result before you add the page. **Move** beside a menu gives a page another place in it, and opens on the place it has now. The other items keep their order. A menu kept in several languages changes in each of them. **Show in menu** on the New page form asks where too.
- **Remove** beside a menu takes the page out of it, after a question. The page itself stays, and the items under it move up to its place. The same happens when a page is deleted for good: before, the items under it left the menu with it. An item that moves up shows only to people who could see it there, and stays hidden when the page was in the bin.
- The menu editor tells you when the menu changed after you opened it, before it saves over that change. Your changes stay in the form. Before, it replaced a page added or moved meanwhile without a word.
- The box that deletes a page says how many menus link to it, with a Capell that asks for it.
- Requires Capell Frontend 1.0.100 or later. It accepted older versions, which lack a class it uses.
- The Key box of a custom menu takes a key you type, for a theme that asks for a menu of its own. Before, it offered the built-in menus only.
- Setup runs inside the admin when you add the extension there, also on a host that allows no commands.
- Setup names a site it was asked to set up and did not find, for example one that was renamed since. Before, it only said that it was complete.
- **Add menu item** asks for a page, or an address, and its name. The other settings are behind **More options**, which opens by itself when one of them is set. Editing an item works the same way.
- A menu item's name follows its page until somebody types another, also when the item is given another page.
- The page list shows each page's address and marks a draft, so that two pages with one name can be told apart.
- Editing an item keeps settings the form does not show, such as a class or an active icon. They used to be lost.
- An item in the menu of a copied site saves without choosing the site again.
- **Hide label** appears as soon as an icon is chosen, and the fields for a permission, a role and a mega menu appear when their option is chosen. They never did.
- **Check saved menu items** calls each item by its name. It said "Item 9".
- Saving a page or a menu clears the menu cache once the change is saved, so people who save at the same moment no longer wait for each other. A menu is saved completely or not at all.
- "Set up your site" leaves a menu somebody has already saved as it is.
- On MySQL a menu keeps the order you give it. MySQL sorts named entries when it stores them, so moving an item changed nothing for visitors, or moved it somewhere else. Items and their children are now stored as a list. Updating turns existing menus into lists, keeps every item and the order visitors see now; if that order is wrong, set it once more. A SiteSpec export no longer leaves out an item because it has a key.
- **New Menu** asks four things: what the menu is for, its name, its site and its language. It suggests the first menu the site does not have yet, and then opens the new menu so that its items can be added there.
- **Delete** in the menu editor is the last entry of the **More** menu, no longer a red button at the top.
- The menu editor says in one line how many pages show the menu, such as **Shown on 118 pages**. Open the line to see them. The whole list used to stand between the menu's items and its Save button.
- A menu item follows its page when Publishing Studio publishes the page's draft or rolls it back.
- **Add to menu** on the page editor now adds the page to the menu, asking which only when the site has more than one the person may update.
- Adding a page inside the menu editor shows the Page field straight away, with the menu's site filled in and plain page names.
- The Empty menus view no longer counts menus with items as empty on SQLite, and no longer fails on PostgreSQL.
- Editing a page item in the menu editor keeps its page. Page names are shown as plain text.
- The page editor no longer has a Navigation tab, which saved nothing. Its sidebar now has an **In menus** line naming the menus that link to the page, each linked to its menu, with an **Add to menu** action.
- The page form's navigation tab now lists, read-only, the menus that already contain the page and points editors to the Navigation editor to add or remove it, instead of implying the field adds the page.
- Blueprint selectors use the registered subject so unrelated blueprint types are not offered or selected by default.

- Global administrators can manage navigation without generated menu permissions; site editors remain restricted to their assigned sites.
- Menu creation keeps the selected, linked, filtered or relation-manager site, and site tab counts refresh after changes.
- Built-in menu handles and item types show translated labels.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
- Added the `navigation_page_references` index table and sync action so page navigation panels can resolve references without scanning the `items` JSON column.
- Automatic menu children follow the same access check on every level. The third level and those below it were read without it. A menu made on a closed page is made for each visitor and not stored.
- Navigation health diagnostics now require both navigation storage tables.

## 2026-06-03

- Replaced the stub `NavigationHealthCheck` with real Diagnostics probes (storage table present, Navigation model registered in the morph map, foundation header render hook registered) so the critical health check no longer reports false-green.
- Populated manifest `capabilities[]` and `cacheSafety.invalidationSources[]` so dependent packages can declare a contract against navigation and tooling can see its cache invalidation triggers.
- Added `capell-app/core` to the composer `require` block to make the existing direct dependency explicit.
- Declared the shipped marketplace screenshots and hero assets in `marketplace.screenshots[]` (previously only one preview image was advertised).
- Rewrote the marketplace summary and composer description to be outcome-focused.
