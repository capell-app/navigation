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
        'row' => ':label · :target',
        'preview' => ':type: :target',
        'page_missing' => ':type: not found',
    ],
    'delete_bulk_modal' => [
        'heading' => 'Delete these menus?',
        'description' => 'For each selected record: This hides the menu and its items from the site. A theme header, footer or layout that shows the menu loses that navigation until it is restored or replaced. Linked pages are unchanged. The menu can be restored from the deleted records filter.',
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
        'description' => 'This hides the menu and its items from the site. A theme header, footer or layout that shows the menu loses that navigation until it is restored or replaced. Linked pages are unchanged. The menu can be restored from the deleted records filter.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Permanently delete these menus?',
        'description' => 'For each selected record: This permanently removes the menu and its items. A theme header, footer or layout that shows the menu loses that navigation until a new menu with the same key is created. Linked pages are unchanged. This cannot be undone.',
    ],
    'force_delete_modal' => [
        'heading' => 'Permanently delete this menu?',
        'description' => 'This permanently removes the menu and its items. A theme header, footer or layout that shows the menu loses that navigation until a new menu with the same key is created. Linked pages are unchanged. This cannot be undone.',
    ],
    'key_in_use' => 'Another menu for the same site and language already uses the key ":key". Change one of the keys, then try again.',
];
