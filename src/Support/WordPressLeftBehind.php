<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Support;

use Illuminate\Support\Str;
use SimpleXMLElement;

/**
 * Counts what a WordPress export holds that this import does not bring: other content types, menu links, a site's own
 * fields, the titles and descriptions of SEO plugins, and comments. The preview names them before anything is written.
 *
 * An export is untrusted, so the number and the length of the names it can make this class hold are limited.
 */
final class WordPressLeftBehind
{
    private const int MAXIMUM_NAMES = 500;

    private const int MAXIMUM_NAME_LENGTH = 80;

    /** @var list<string> */
    private const array SEO_FIELDS = [
        '_yoast_wpseo_title',
        '_yoast_wpseo_metadesc',
        'rank_math_title',
        'rank_math_description',
        '_aioseo_title',
        '_aioseo_description',
        '_seopress_titles_title',
        '_seopress_titles_desc',
        '_genesis_title',
        '_genesis_description',
    ];

    /**
     * What WordPress keeps for its own theme, updates and privacy screens. Nobody misses it on a new site.
     *
     * @var list<string>
     */
    private const array WORDPRESS_RECORDS = [
        'attachment',
        'revision',
        'custom_css',
        'customize_changeset',
        'oembed_cache',
        'user_request',
        'wp_global_styles',
        'wp_template',
        'wp_template_part',
        'wp_font_family',
        'wp_font_face',
    ];

    /** @var array<string, int> */
    private array $otherTypes = [];

    /** @var array<string, int> */
    private array $ownFields = [];

    private int $menuLinks = 0;

    private int $itemsWithSeoText = 0;

    private int $comments = 0;

    /** An item that is neither a page nor a post. Its files come with the pages, so an attachment is not left behind. */
    public function addOtherItem(string $postType, string $content): void
    {
        if ($postType === '' || in_array($postType, self::WORDPRESS_RECORDS, true)) {
            return;
        }

        if ($postType === 'nav_menu_item') {
            $this->menuLinks++;

            return;
        }

        // A block theme keeps a whole menu in one item, with a block for each link.
        if ($postType === 'wp_navigation') {
            $this->menuLinks += max(1, preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\b/', $content) ?: 0);

            return;
        }

        $this->count($this->otherTypes, $postType);
    }

    /** The fields and comments of a page or a post that is imported. A name that starts with "_" is WordPress's or a plugin's own. */
    public function addFieldsOf(SimpleXMLElement $wp): void
    {
        $names = [];
        $hasSeoText = false;

        foreach ($wp->postmeta as $postmeta) {
            $name = trim((string) $postmeta->meta_key);

            if ($name === '' || trim((string) $postmeta->meta_value) === '') {
                continue;
            }

            if (in_array($name, self::SEO_FIELDS, true)) {
                $hasSeoText = true;

                continue;
            }

            if (! str_starts_with($name, '_') && ! str_starts_with($name, 'rank_math_')) {
                $names[$name] = true;
            }
        }

        foreach (array_keys($names) as $name) {
            $this->count($this->ownFields, (string) $name);
        }

        if ($hasSeoText) {
            $this->itemsWithSeoText++;
        }

        foreach ($wp->comment as $comment) {
            // A link back from another site is stored as a comment too, and nobody wrote it.
            if (! in_array(trim((string) $comment->comment_type), ['pingback', 'trackback'], true)) {
                $this->comments++;
            }
        }
    }

    /**
     * @return array{other_types: array<string, int>, menu_links: int, own_fields: array<string, int>, seo_texts: int, comments: int}
     */
    public function toArray(): array
    {
        arsort($this->otherTypes);
        arsort($this->ownFields);

        return [
            'other_types' => $this->otherTypes,
            'menu_links' => $this->menuLinks,
            'own_fields' => $this->ownFields,
            'seo_texts' => $this->itemsWithSeoText,
            'comments' => $this->comments,
        ];
    }

    /** @param  array<string, int>  $counts */
    private function count(array &$counts, string $name): void
    {
        $name = Str::limit(preg_replace('/[^\P{C}]+/u', '', $name) ?? '', self::MAXIMUM_NAME_LENGTH);

        if ($name === '' || (! isset($counts[$name]) && count($counts) >= self::MAXIMUM_NAMES)) {
            return;
        }

        $counts[$name] = ($counts[$name] ?? 0) + 1;
    }
}
