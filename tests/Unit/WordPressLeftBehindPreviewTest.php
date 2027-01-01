<?php

declare(strict_types=1);

namespace Tests\Packages\WordPressImporter\Unit;

use Capell\WordPressImporter\Services\WxrReader;
use Illuminate\Support\Facades\Artisan;

function wordPressExportWith(string $items): string
{
    $path = tempnam(sys_get_temp_dir(), 'wxr-left-behind-');
    assert(is_string($path));
    file_put_contents($path, '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>Site</title><wp:wxr_version>1.2</wp:wxr_version>' . $items . '</channel></rss>');

    return $path;
}

function wordPressField(string $name, string $value): string
{
    return sprintf('<wp:postmeta><wp:meta_key>%s</wp:meta_key><wp:meta_value><![CDATA[%s]]></wp:meta_value></wp:postmeta>', $name, $value);
}

it('names the other types, menus, own fields, SEO texts and comments that stay behind, with counts', function (): void {
    $path = wordPressExportWith(
        '<item><title>Chair</title><wp:post_id>1</wp:post_id><wp:post_type>page</wp:post_type>'
            . wordPressField('price', '12') . wordPressField('_price', 'field_1') . wordPressField('colour', '') . wordPressField('_yoast_wpseo_title', 'Buy a chair') . '</item>'
        . '<item><title>Table</title><wp:post_id>2</wp:post_id><wp:post_type>post</wp:post_type>' . wordPressField('price', '30') . wordPressField('colour', 'red')
            . '<wp:comment><wp:comment_content>Lovely</wp:comment_content><wp:comment_type>comment</wp:comment_type></wp:comment>'
            . '<wp:comment><wp:comment_content>Link</wp:comment_content><wp:comment_type>pingback</wp:comment_type></wp:comment></item>'
        . '<item><title>Oak</title><wp:post_id>3</wp:post_id><wp:post_type>product</wp:post_type></item>'
        . '<item><title>Elm</title><wp:post_id>4</wp:post_id><wp:post_type>product</wp:post_type></item>'
        . '<item><title>Fair</title><wp:post_id>5</wp:post_id><wp:post_type>event</wp:post_type></item>'
        . '<item><title>Home</title><wp:post_id>6</wp:post_id><wp:post_type>nav_menu_item</wp:post_type></item>'
        . '<item><title>Menu</title><wp:post_id>7</wp:post_id><wp:post_type>wp_navigation</wp:post_type><content:encoded><![CDATA[<!-- wp:navigation-link {"label":"A"} /--><!-- wp:navigation-link {"label":"B"} /-->]]></content:encoded></item>'
        . '<item><title>Photo</title><wp:post_id>8</wp:post_id><wp:post_type>attachment</wp:post_type></item>'
        . '<item><title>Styles</title><wp:post_id>9</wp:post_id><wp:post_type>wp_global_styles</wp:post_type></item>',
    );
    $expected = [
        'other_types' => ['product' => 2, 'event' => 1],
        'menu_links' => 3,
        'own_fields' => ['price' => 2, 'colour' => 1],
        'seo_texts' => 1,
        'comments' => 1,
    ];

    try {
        expect(Artisan::call('wordpress-importer:import', ['path' => $path, '--json' => true]))->toBe(0);
        /** @var array<string, mixed> $json */
        $json = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        expect($json['left_behind'])->toBe($expected);

        expect(Artisan::call('wordpress-importer:import', ['path' => $path]))->toBe(0);
        expect(Artisan::output())->toContain('product (2)', 'event (1)', 'price (2)', 'colour (1)', __('capell-wordpress-importer::commands.import.left_behind.menu_links', ['count' => 3]), __('capell-wordpress-importer::commands.import.left_behind.comments', ['count' => 1]));
    } finally {
        unlink($path);
    }
});

it('says nothing stays behind when the export only holds pages and posts', function (): void {
    $path = wordPressExportWith('<item><title>About</title><wp:post_id>1</wp:post_id><wp:post_type>page</wp:post_type></item>');

    try {
        expect(Artisan::call('wordpress-importer:import', ['path' => $path]))->toBe(0);
        expect(Artisan::output())->not->toContain(__('capell-wordpress-importer::commands.import.left_behind.heading'));
    } finally {
        unlink($path);
    }
});

it('keeps the names of an unfriendly export short, few and free of control characters', function (): void {
    $fields = implode('', array_map(static fn (int $number): string => wordPressField('field' . $number, 'x'), range(1, 700)));
    $path = wordPressExportWith(
        '<item><title>About</title><wp:post_id>1</wp:post_id><wp:post_type>page</wp:post_type>' . $fields . '</item>'
        . '<item><title>Odd</title><wp:post_id>2</wp:post_id><wp:post_type>&lt;error&gt;' . "\u{202E}" . str_repeat('a', 300) . '</wp:post_type></item>',
    );

    try {
        $leftBehind = (new WxrReader)->read($path)->metadata['left_behind'];
        assert(is_array($leftBehind) && is_array($leftBehind['own_fields']) && is_array($leftBehind['other_types']));
        $type = (string) array_key_first($leftBehind['other_types']);

        expect(count($leftBehind['own_fields']))->toBeLessThanOrEqual(500)
            ->and(mb_strlen($type))->toBeLessThan(100)
            ->and($type)->not->toContain("\u{202E}");

        expect(Artisan::call('wordpress-importer:import', ['path' => $path]))->toBe(0);
        $output = Artisan::output();
        expect($output)->toContain('<error>')
            ->and(substr_count($output, 'field'))->toBeLessThan(30);
    } finally {
        unlink($path);
    }
});
