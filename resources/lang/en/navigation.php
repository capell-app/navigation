<?php

declare(strict_types=1);

return [
    'list_kit' => [
        'total' => 'All menus',
        'live' => 'Live',
        'not_live' => 'Not live',
        'empty' => 'Empty menus',
        'publish_state' => 'Visibility',
        'empty_filter' => 'Only menus with no items',
    ],
    'items_column' => [
        'more' => '+:count more',
    ],
    'item_target' => [
        'preview' => ':type: :target',
        'page_missing' => ':type: not found',
        'page_in_bin' => 'In the bin',
        'page_not_live' => 'Not live',
        'page_not_in_language' => "Not in this menu's language",
    ],
    'changed_meanwhile' => [
        'title' => 'This menu was changed after you opened it',
        'body' => 'Nothing was saved, and your changes are still here. Reload to see the newer menu, or save again to replace it with yours.',
        'reload' => 'Reload',
    ],
    'delete_bulk_modal' => [
        'heading' => 'Delete these menus?',
        'description' => 'For each selected record: This hides the menu and its items. Any theme header, footer or layout showing it loses that navigation until the menu is restored or replaced. Linked pages are unchanged. Restore from the deleted records filter.',
    ],
    'reorder' => [
        'action' => 'Reorder',
        'heading' => 'Reorder :name',
        'description' => 'Drag items to change their order or nesting. To add, rename or remove items, edit the menu.',
        'saved' => 'Menu order saved',
        'changed' => 'This menu changed since you opened it. Close this panel and try again.',
        'untitled' => 'Untitled item',
    ],
    'delete_modal' => [
        'heading' => 'Delete this menu?',
        'description' => 'This hides the menu and its items. Any theme header, footer or layout showing it loses that navigation until the menu is restored or replaced. Linked pages are unchanged. Restore it from the deleted records filter.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Permanently delete these menus?',
        'description' => 'For each selected record: This permanently removes the menu and its items. Any theme header, footer or layout showing it loses that navigation until a menu with the same key is created. Linked pages are unchanged. This cannot be undone.',
    ],
    'force_delete_modal' => [
        'heading' => 'Permanently delete this menu?',
        'description' => 'This permanently removes the menu and its items. Any theme header, footer or layout showing it loses that navigation until a menu with the same key is created. Linked pages are unchanged. This cannot be undone.',
    ],
    'key_in_use' => 'Another menu for the same site and language already uses the key ":key". Change one of the keys, then try again.',
];
