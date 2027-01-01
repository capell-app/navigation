<?php

declare(strict_types=1);

return [
    'list_kit' => [
        'total' => 'Alle Menüs',
        'live' => 'Online',
        'not_live' => 'Nicht online',
        'empty' => 'Leere Menüs',
        'publish_state' => 'Sichtbarkeit',
        'empty_filter' => 'Nur Menüs ohne Einträge',
    ],
    'items_column' => [
        'more' => '+:count weitere',
    ],
    'item_target' => [
        'preview' => ':type: :target',
        'page_missing' => ':type: nicht gefunden',
        'page_in_bin' => 'Im Papierkorb',
        'page_not_live' => 'Nicht live',
        'page_not_in_language' => 'Nicht in der Sprache dieses Menüs',
    ],
    'changed_meanwhile' => [
        'title' => 'Dieses Menü wurde geändert, nachdem Sie es geöffnet haben',
        'body' => 'Es wurde nichts gespeichert, und Ihre Änderungen sind noch da. Laden Sie neu, um das neuere Menü zu sehen, oder speichern Sie erneut, um es durch Ihres zu ersetzen.',
        'reload' => 'Neu laden',
    ],
    'delete_bulk_modal' => [
        'heading' => 'Diese Menüs löschen?',
        'description' => 'Für jeden ausgewählten Datensatz: Dadurch werden das Menü und seine Einträge auf der Website ausgeblendet. Ein Theme-Header, -Footer oder -Layout, der dieses Menü anzeigt, verliert diese Navigation, bis das Menü wiederhergestellt oder ersetzt wird. Verknüpfte Seiten bleiben unverändert. Das Menü kann über den Filter für gelöschte Datensätze wiederhergestellt werden.',
    ],
    'reorder' => [
        'action' => 'Neu anordnen',
        'heading' => ':name neu anordnen',
        'description' => 'Ziehen Sie Einträge, um ihre Reihenfolge oder Verschachtelung zu ändern. Zum Hinzufügen, Umbenennen oder Entfernen bearbeiten Sie das Menü.',
        'saved' => 'Menüreihenfolge gespeichert',
        'changed' => 'Dieses Menü wurde geändert, seit Sie es geöffnet haben. Schließen Sie dieses Fenster und versuchen Sie es erneut.',
        'untitled' => 'Eintrag ohne Titel',
    ],
    'delete_modal' => [
        'heading' => 'Dieses Menü löschen?',
        'description' => 'Dadurch werden das Menü und seine Einträge auf der Website ausgeblendet. Ein Theme-Header, -Footer oder -Layout, der dieses Menü anzeigt, verliert diese Navigation, bis das Menü wiederhergestellt oder ersetzt wird. Verknüpfte Seiten bleiben unverändert. Das Menü kann über den Filter für gelöschte Datensätze wiederhergestellt werden.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Diese Menüs endgültig löschen?',
        'description' => 'Für jeden ausgewählten Datensatz: Dadurch werden das Menü und seine Einträge endgültig entfernt. Ein Theme-Header, -Footer oder -Layout, der dieses Menü anzeigt, verliert diese Navigation, bis ein neues Menü mit demselben Schlüssel erstellt wird. Verknüpfte Seiten bleiben unverändert. Dies kann nicht rückgängig gemacht werden.',
    ],
    'force_delete_modal' => [
        'heading' => 'Dieses Menü endgültig löschen?',
        'description' => 'Dadurch werden das Menü und seine Einträge endgültig entfernt. Ein Theme-Header, -Footer oder -Layout, der dieses Menü anzeigt, verliert diese Navigation, bis ein neues Menü mit demselben Schlüssel erstellt wird. Verknüpfte Seiten bleiben unverändert. Dies kann nicht rückgängig gemacht werden.',
    ],
    'key_in_use' => 'Ein anderes Menü für dieselbe Website und Sprache verwendet bereits den Schlüssel „:key“. Ändern Sie einen der Schlüssel und versuchen Sie es dann erneut.',
];
