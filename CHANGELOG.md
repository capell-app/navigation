# Changelog

All notable changes to `capell-app/navigation` will be documented in this file.

## Unreleased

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
- Navigation health diagnostics now require both navigation storage tables.

## 2026-06-03

- Replaced the stub `NavigationHealthCheck` with real Diagnostics probes (storage table present, Navigation model registered in the morph map, foundation header render hook registered) so the critical health check no longer reports false-green.
- Populated manifest `capabilities[]` and `cacheSafety.invalidationSources[]` so dependent packages can declare a contract against navigation and tooling can see its cache invalidation triggers.
- Added `capell-app/core` to the composer `require` block to make the existing direct dependency explicit.
- Declared the shipped marketplace screenshots and hero assets in `marketplace.screenshots[]` (previously only one preview image was advertised).
- Rewrote the marketplace summary and composer description to be outcome-focused.
