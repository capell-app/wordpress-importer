<?php

declare(strict_types=1);

return [
    'import' => [
        'update_fields_invalid' => 'Unknown update fields: :fields. Use :allowed.',
        'taxonomy_names' => [
            'category' => 'Categories',
            'tag' => 'Tags',
        ],
        'actor_not_found' => 'The selected import actor could not be found.',
        'target_site_not_found' => 'The selected import site could not be found.',
        'description' => 'Read a WordPress WXR export and build a Migration Assistant preview.',
        'path_required' => 'A WordPress WXR export path is required.',
        'path_missing' => 'WordPress export [:path] could not be found.',
        'option_required' => 'The :option option is required when executing a WordPress WXR import.',
        'files_left_out' => 'These files did not come over, because they are no pictures or the old site does not give them: :files. The pages still link to the old site for them. If the old site was only out of reach, undo this import before anybody edits the pages, then import the file again: importing again without undoing does not fetch them. Otherwise upload them here, then change the links.',
        'invalid_wxr' => 'WordPress export [:path] is not a readable WXR XML export.',
        'export_cut_off' => 'WordPress export [:path] cannot be read to its end, so nothing was imported. It was cut off, or it holds a character that XML does not allow. Export again in WordPress, in smaller parts if the site is large.',
        'target_label' => 'WordPress WXR import',
        'read_summary' => 'WordPress rows read from :filename: :count.',
        'omitted_summary' => 'Malformed page or post items omitted from this partial preview: :count. Diagnostics shown: :shown. Repair the export and preview it again.',
        'item_omitted' => 'Item :item skipped: :reason',
        'missing_id' => 'missing wp:post_id',
        'missing_title' => 'missing title',
        'invalid_item' => 'invalid item',
        'executed_summary' => 'Pages imported: :pages. Page URLs imported: :page_urls. Migration Assistant session: :session.',
        'duplicate_source_identity' => 'Skipped because :source already exists in Capell.',
        'redirect_note' => 'Created from a WordPress WXR old permalink after import.',
        'left_behind' => [
            'heading' => 'This import brings pages and posts. These stay behind in WordPress:',
            'other_types' => 'Other content, with the number of items: :list.',
            'menu_links' => 'Menus, with the number of links: :count.',
            'own_fields' => 'Your own fields, with the number of pages and posts that use each: :list.',
            'seo_texts' => 'Search titles and descriptions from an SEO plugin, on this many pages and posts: :count.',
            'comments' => 'Comments on pages and posts: :count.',
            'and_more' => ':list and :count more',
        ],
        'columns' => [
            'rows' => 'Rows',
            'creates' => 'Creates',
            'skips' => 'Skips',
            'target' => 'Target',
        ],
    ],
];
