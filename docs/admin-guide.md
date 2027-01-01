# Using Navigation

This guide is for editors who build site menus and owners deciding how menus are structured. Every step uses the labels you see on screen.

## Using Navigation (editor how-to)

### How to build a menu

1. Go to **Menus**.
2. Press the New Menu button. Under **What is this menu for?**, choose **Main menu**, **Footer menu**, **Sub-footer menu** or **Custom menu**. The first three connect the menu to the matching place in your theme. Choose **Custom menu** only when your developer gave you a key.
3. Choose the site and, when needed, the language for this menu. A menu of each kind can be used once for the same site and language.
4. Press **Create**. The new menu opens. Start with **Build from published pages** to add your top-level pages, or add items one at a time with **Add a page** or **Add a custom link**. Use **Add a custom link** for another site.
5. Save the menu.

![An editor reviews site navigation records and their scope and status.](screenshots/navigation-admin-index.png)

### How to reorder and nest links

1. Open the menu in the editor.
2. Click a link's name, or **Edit**, to change it. Everything else is in the three-dot menu beside it.
3. Drag a link by its handle, or use **Move up** and **Move down** in that menu.
4. To nest a link under the one above it, drag it across or choose **Make it a sub-item**. **Move out one level** moves it back.
5. **Remove** takes a link, and any links under it, out of the menu.
6. Save the menu. Leaving without saving asks first.

### How to make a dropdown or mega menu

1. Nest links under a parent item.
2. On the parent item, choose how its children open: **Standard dropdown** or **Mega menu**.
3. Save the menu.

### How to make a menu appear in a theme location

1. Create a menu and choose **Main menu**, **Footer menu** or **Sub-footer menu** under **What is this menu for?**. The theme renders the menu that matches its place.
2. For any other place your theme offers, choose **Custom menu** and enter the key your developer gave you.
3. Choose the site and language, then save.
4. Preview the public page. The theme decides where that key appears; there is no separate Header or Footer assignment control.

### How to manage menus from a site

1. Open the site you are working on.
2. Use the **Menus** area on the site to add or edit the menus that belong to it.
3. Save. This keeps each site's menus together in one place.

![An editor manages navigations directly from the site edit screen.](screenshots/site-relation-manager-for-navigations.png)

### How to see which menus contain a page

1. Open the page.
2. Below the page's content, open the **Menus** tab. It has one line for each menu the page is in, with its place, such as “Main menu, under Services”, or says it is in none. An Author, who may not publish, reads here whom to ask instead.
3. Choose **Add to menu**. If there is more than one menu, choose which. Under **Where**, choose the start, the end, or a place after or inside an item. The line below shows the result. The other items keep their order.
4. Choose **Move** beside a menu to give the page another place in it. It opens on the place the page has now.
5. Choose **Remove** beside a menu to take the page out of it. The page itself stays. If other items stand under it, the question says how many. They move up to its place, and only the people who could see them there still see them.
6. Choose the menu's name to open the menu itself.

A menu kept in several languages changes in each of them, at the matching item. If an item you chose is no longer there, the page goes to the end of that level and a message says so.

When you create a page, **Show in menu** asks **Where** in the same way.

Whoever may publish the page, such as an Editor, can do all of this in the menus of the page's own site. Opening a menu and rearranging the whole of it needs the permission to change menus, which an Administrator has.

If a menu changes while you have it open in the menu editor, for example because somebody adds a page to it, saving tells you first. Your changes stay in the form. Choose **Reload** to see the newer menu, or save again to replace it with yours.

![The Menus tab of the page editor names the menus that link to the page.](screenshots/page-form-navigation-tab.png)

## Rolling out Navigation (for owners)

### Turn on first

- A header menu with your main pages. Get the primary navigation right before adding footer menus or dropdowns.

### Add when needed

| Need                                   | Enable                                 |
| -------------------------------------- | -------------------------------------- |
| Group related pages under one heading  | Nested links (a **Standard dropdown**) |
| A large menu with sections and columns | A **Mega menu**                        |
| Links at the bottom of every page      | A **Footer menu**                      |

### Don't enable yet

- Avoid mega menus until you have enough pages to fill them. A simple dropdown is clearer for small sites.

### Who does what

| Role       | First useful screen                                            |
| ---------- | -------------------------------------------------------------- |
| Editor     | The page's **Menus** tab: put a page into a menu or move it    |
| Site owner | **Menus**: arrange each menu, and review its site and language |

## Troubleshooting for editors

| What you see                         | What it means                                                                                   | What to do                                                                                                    |
| ------------------------------------ | ----------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| A new menu isn't showing on the site | Its key is not one the theme renders, or the menu is not eligible for the current site/language | Match the menu **Key** to the theme's rendered key, check the site and language, then preview the public page |
| A link goes to the wrong place       | The page reference or external URL is wrong                                                     | Open the link and fix its target                                                                              |
| A dropdown isn't opening             | Its child links aren't nested, or the layout isn't set                                          | Nest the links under the parent and set **Standard dropdown** or **Mega menu**                                |
| A menu item points to a deleted page | The page it linked to no longer exists                                                          | Remove or repoint the link, then save                                                                         |
