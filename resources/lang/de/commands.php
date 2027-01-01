<?php

declare(strict_types=1);

return [
    'import' => [
        'update_fields_invalid' => 'Unbekannte Aktualisierungsfelder: :fields. Verwenden Sie :allowed.',
        'taxonomy_names' => [
            'category' => 'Kategorien',
            'tag' => 'Schlagwörter',
        ],
        'actor_not_found' => 'Der ausgewählte Importbenutzer wurde nicht gefunden.',
        'target_site_not_found' => 'Die ausgewählte Import-Website wurde nicht gefunden.',
        'description' => 'Liest einen WordPress-WXR-Export und erstellt eine Migration-Assistant-Vorschau.',
        'path_required' => 'Ein Pfad zum WordPress-WXR-Export ist erforderlich.',
        'path_missing' => 'Der WordPress-Export [:path] wurde nicht gefunden.',
        'option_required' => 'Die Option :option ist erforderlich, wenn ein WordPress-WXR-Import ausgeführt wird.',
        'files_left_out' => 'Diese Dateien kamen nicht mit, weil sie keine Bilder sind oder die alte Website sie nicht liefert: :files. Die Seiten verweisen dafür noch auf die alte Website. War die alte Website nur nicht erreichbar, machen Sie diesen Import rückgängig, bevor jemand die Seiten bearbeitet, und importieren Sie die Datei dann noch einmal: Ein neuer Import ohne Rückgängigmachen holt sie nicht. Laden Sie die Dateien sonst hier hoch, und ändern Sie dann die Links.',
        'invalid_wxr' => 'Der WordPress-Export [:path] ist kein lesbarer WXR-XML-Export.',
        'export_cut_off' => 'Der WordPress-Export [:path] lässt sich nicht bis zum Ende lesen, daher wurde nichts importiert. Er wurde abgeschnitten oder enthält ein Zeichen, das in XML nicht erlaubt ist. Exportieren Sie in WordPress erneut, bei einer großen Website in kleineren Teilen.',
        'target_label' => 'WordPress-WXR-Import',
        'read_summary' => 'Aus :filename gelesene WordPress-Zeilen: :count.',
        'omitted_summary' => 'Fehlerhafte Seiten- oder Beitragselemente, die in dieser unvollständigen Vorschau ausgelassen wurden: :count. Angezeigte Diagnosen: :shown. Reparieren Sie den Export und erstellen Sie die Vorschau erneut.',
        'item_omitted' => 'Element :item übersprungen: :reason',
        'missing_id' => 'wp:post_id fehlt',
        'missing_title' => 'Titel fehlt',
        'invalid_item' => 'ungültiges Element',
        'executed_summary' => 'Importierte Seiten: :pages. Importierte Seiten-URLs: :page_urls. Migration-Assistant-Sitzung: :session.',
        'duplicate_source_identity' => 'Übersprungen, weil :source bereits in Capell vorhanden ist.',
        'redirect_note' => 'Nach dem Import aus einem alten WordPress-WXR-Permalink erstellt.',
        'left_behind' => [
            'heading' => 'Dieser Import übernimmt Seiten und Beiträge. Das bleibt in WordPress zurück:',
            'other_types' => 'Andere Inhalte, mit der Anzahl der Einträge: :list.',
            'menu_links' => 'Menüs, mit der Anzahl der Links: :count.',
            'own_fields' => 'Ihre eigenen Felder, mit der Anzahl der Seiten und Beiträge, die sie nutzen: :list.',
            'seo_texts' => 'Suchtitel und Beschreibungen aus einem SEO-Plugin, auf so vielen Seiten und Beiträgen: :count.',
            'comments' => 'Kommentare zu Seiten und Beiträgen: :count.',
            'and_more' => ':list und :count weitere',
        ],
        'columns' => [
            'rows' => 'Zeilen',
            'creates' => 'Erstellt',
            'skips' => 'Übersprungen',
            'target' => 'Ziel',
        ],
    ],
];
