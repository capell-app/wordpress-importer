<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\RetryImportSessionAction;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Events\ImportCompleted;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\MediaIngestService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\SiteImportService;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\UrlManager\Models\RedirectRule;
use Capell\WordPressImporter\Actions\ExecuteWordPressWxrImportAction;
use Capell\WordPressImporter\Support\WordPressImportedFields;
use Capell\WordPressImporter\Tests\Fixtures\StaticWordPressMediaHostResolver;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Notification::fake();
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));

    if (! Schema::hasTable('url_manager_redirect_rules')) {
        (require dirname(__DIR__, 3) . '/url-manager/database/migrations/2026_05_31_000001_create_url_manager_redirect_rules_table.php')->up();
    }

    if (! Schema::hasColumn('url_manager_redirect_rules', 'site_scope_key')) {
        (require dirname(__DIR__, 3) . '/url-manager/database/migrations/2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table.php')->up();
    }

    Storage::fake('public');
    Http::fake([
        'https://example.test/uploads/executable.jpg' => Http::response(wordpressTestImageBytes(), 200, ['Content-Type' => 'image/png']),
    ]);
    app()->instance(ResolvesHostAddresses::class, new StaticWordPressMediaHostResolver([
        'example.test' => ['93.184.216.34'],
    ]));
});

it('executes a WordPress WXR import through the console command into pages and redirects', function (): void {
    $actor = auth()->user();
    throw_unless($actor instanceof User, RuntimeException::class, 'Expected an authenticated admin user.');
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    auth()->logout();

    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-command-execute-');
    file_put_contents($path, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0"
    xmlns:dc="http://purl.org/dc/elements/1.1/"
    xmlns:content="http://purl.org/rss/1.0/modules/content/"
    xmlns:wp="http://wordpress.org/export/1.2/">
    <channel>
        <title>Executable WordPress Site</title>
        <wp:wxr_version>1.2</wp:wxr_version>
        <item>
            <title>Executable WP page</title>
            <link>https://example.test/legacy-executable-page/</link>
            <content:encoded><![CDATA[<p>Executable body <img src="https://example.test/uploads/executable.jpg" alt="Imported"></p>]]></content:encoded>
            <wp:post_id>141</wp:post_id>
            <wp:post_name>executable-wp-page</wp:post_name>
            <wp:post_type>page</wp:post_type>
            <wp:status>publish</wp:status>
            <wp:post_date>2026-05-01 12:00:00</wp:post_date>
            <dc:creator>ben</dc:creator>
        </item>
        <item>
            <title>Executable image</title>
            <wp:post_id>143</wp:post_id>
            <wp:post_type>attachment</wp:post_type>
            <wp:post_parent>141</wp:post_parent>
            <wp:attachment_url>https://example.test/uploads/executable.jpg</wp:attachment_url>
        </item>
    </channel>
</rss>
XML);

    // Redirects intentionally rejects redirect writes inside a transaction.
    // RefreshDatabase holds the test in one, so suspend it around this command.
    DB::commit();

    try {
        $exitCode = Artisan::call('wordpress-importer:import', [
            'path' => $path,
            '--execute' => true,
            '--json' => true,
            '--site-id' => $site->getKey(),
            '--layout-id' => $layout->getKey(),
            '--type-id' => $type->getKey(),
            '--actor-id' => $actor->getKey(),
        ]);
    } finally {
        DB::beginTransaction();
    }

    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    $page = Page::query()->withoutGlobalScopes()->where('name', 'Executable WP page')->firstOrFail();
    $redirectRule = RedirectRule::query()->where('source_url', '/legacy-executable-page')->firstOrFail();
    $session = ImportSession::query()->whereKey(data_get($output, 'session.id'))->firstOrFail();

    expect($exitCode)->toBe(0)
        ->and(data_get($output, 'report.pages_created'))->toBe(1)
        ->and(data_get($output, 'destination.message'))->toBeString()->not->toBeEmpty()
        ->and(PageUrl::query()->where('pageable_id', $page->getKey())->where('url', '/executable-wp-page')->exists())->toBeTrue()
        ->and($redirectRule->target_url)->toBe('/executable-wp-page')
        ->and($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->source_environment)->toBe('wordpress-wxr')
        ->and(data_get($session->result_summary, 'wordpress_checkpoint.next_chunk_index'))
        ->toBe(data_get($session->result_summary, 'wordpress_checkpoint.total_chunks'))
        ->and(data_get($session->result_summary, 'wordpress_media.imported_count'))->toBe(1)
        ->and($page->refresh()->meta['content'] ?? null)->not->toContain('https://example.test/uploads/executable.jpg');
});

it('finishes a command import and names the picture that the old site does not give', function (): void {
    // Outcome: one missing picture ended the command in a stack trace, with the import marked as failed.
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 503)]);
    $site = Site::factory()->withTranslations()->create();
    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-missing-picture-');
    file_put_contents($path, wordpressHoursExport('Hours', '<p>Open on Mondays.</p>', 'Mondays'));
    $options = [
        'path' => $path,
        '--execute' => true,
        '--json' => true,
        '--site-id' => $site->getKey(),
        '--layout-id' => Layout::factory()->create()->getKey(),
        '--type-id' => Blueprint::factory()->page()->create()->getKey(),
        '--actor-id' => auth()->id(),
    ];

    DB::commit();

    try {
        $exitCode = Artisan::call('wordpress-importer:import', $options);
    } finally {
        DB::beginTransaction();
    }

    $session = ImportSession::query()->where('source_environment', 'wordpress-wxr')->latest('id')->firstOrFail();

    expect($exitCode)->toBe(0)
        ->and($session->status)->toBe(ImportSessionStatus::Completed)
        ->and(json_encode(data_get($session->result_summary, 'notes'), JSON_THROW_ON_ERROR))->toContain('hours.png');
});

it('requires target ids when executing', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-command-execute-missing-');
    file_put_contents($path, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
    <channel>
        <title>Executable WordPress Site</title>
        <wp:wxr_version>1.2</wp:wxr_version>
    </channel>
</rss>
XML);

    Artisan::call('wordpress-importer:import', [
        'path' => $path,
        '--execute' => true,
    ]);
})->throws(RuntimeException::class);

it('preserves completed WordPress imports when completion listeners fail', function (): void {
    Storage::fake('local');
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $path = 'imports/completed.wxr';
    Storage::disk('local')->put($path, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
    <channel>
        <title>Completed import</title><wp:wxr_version>1.2</wp:wxr_version>
        <item>
            <title>Completed page</title><wp:post_id>201</wp:post_id>
            <wp:post_name>completed-page</wp:post_name><wp:post_type>page</wp:post_type>
        </item>
    </channel>
</rss>
XML);
    Event::listen(ImportCompleted::class, static function (): never {
        throw new RuntimeException('Completion listener failed');
    });

    expect(fn () => ExecuteWordPressWxrImportAction::run(Storage::disk('local')->path($path), wordpressImportTarget($site, $layout, $type)))
        ->toThrow(RuntimeException::class, 'Completion listener failed');

    $session = ImportSession::query()->sole();
    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->failure_reason)->toBeNull()
        ->and($session->rollbackReports()->count())->toBe(1)
        ->and($session->result_summary['pages_created'] ?? null)->toBe(1);
});

it('imports parent relationships across spool chunk boundaries', function (): void {
    config()->set('wordpress-importer.spool.chunk_rows', 1);
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-parent-chunks-');
    throw_unless(is_string($path), RuntimeException::class, 'Expected a temporary WXR path.');

    file_put_contents($path, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
    <channel>
        <title>Chunk Parent Site</title>
        <wp:wxr_version>1.2</wp:wxr_version>
        <item>
            <title>Parent page</title><wp:post_id>201</wp:post_id><wp:post_name>parent</wp:post_name>
            <wp:post_type>page</wp:post_type><wp:post_parent>0</wp:post_parent>
        </item>
        <item>
            <title>Child page</title><wp:post_id>202</wp:post_id><wp:post_name>child</wp:post_name>
            <wp:post_type>page</wp:post_type><wp:post_parent>201</wp:post_parent>
        </item>
    </channel>
</rss>
XML);

    $result = ExecuteWordPressWxrImportAction::run(
        $path,
        wordpressImportTarget($site, $layout, $type),
    );
    $parent = Page::query()->withoutGlobalScopes()->where('name', 'Parent page')->firstOrFail();
    $child = Page::query()->withoutGlobalScopes()->where('name', 'Child page')->firstOrFail();
    $parentId = $parent->getKey();
    $childParentId = $child->getAttribute('parent_id');

    throw_unless(is_int($parentId) || is_string($parentId), RuntimeException::class, 'Expected a scalar parent page id.');
    throw_unless(is_int($childParentId) || is_string($childParentId), RuntimeException::class, 'Expected a scalar child parent id.');

    expect($result->session->status)->toBe(ImportSessionStatus::Completed)
        ->and(data_get($result->session->result_summary, 'wordpress_checkpoint.total_chunks'))->toBe(2)
        ->and($childParentId)->toBe($parentId);
});

it('resumes failed media downloads from the persisted session checkpoint', function (): void {
    $attempt = 0;
    Http::fake(function () use (&$attempt): PromiseInterface {
        $attempt++;

        return $attempt === 1
            ? Http::response('', 503)
            : Http::response(wordpressTestImageBytes(), 200, ['Content-Type' => 'image/png']);
    });
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-media-resume-');
    throw_unless(is_string($path), RuntimeException::class, 'Expected a temporary WXR path.');

    file_put_contents($path, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
    <channel>
        <title>Resume Media Site</title>
        <wp:wxr_version>1.2</wp:wxr_version>
        <item>
            <title>Resume page</title>
            <content:encoded><![CDATA[<p><img src="https://example.test/uploads/resume.jpg"></p>]]></content:encoded>
            <wp:post_id>301</wp:post_id><wp:post_name>resume</wp:post_name><wp:post_type>page</wp:post_type>
            <wp:attachment_url>https://example.test/uploads/resume.jpg</wp:attachment_url>
        </item>
    </channel>
</rss>
XML);

    try {
        ExecuteWordPressWxrImportAction::run(
            $path,
            wordpressImportTarget($site, $layout, $type),
        );
    } catch (RuntimeException $runtimeException) {
        expect($runtimeException->getMessage())->toContain('pending download');
    }

    $session = ImportSession::query()->where('source_environment', 'wordpress-wxr')->latest('id')->firstOrFail();

    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and(data_get($session->result_summary, 'wordpress_checkpoint.next_chunk_index'))
        ->toBe(data_get($session->result_summary, 'wordpress_checkpoint.total_chunks'))
        ->and(RetryImportSessionAction::canRetry($session))->toBeTrue();

    Queue::fake();
    RetryImportSessionAction::run($session);
    $queuedJob = null;

    Queue::assertPushed(ExecuteImportPlanJob::class, function (ExecuteImportPlanJob $job) use (&$queuedJob, $session): bool {
        $queuedJob = $job;

        return $job->importSessionId === $session->getKey();
    });

    expect($queuedJob)->toBeInstanceOf(ExecuteImportPlanJob::class);
    throw_unless($queuedJob instanceof ExecuteImportPlanJob, RuntimeException::class, 'Expected a queued import plan job.');

    $queuedJob->handle(
        resolve(PackageReader::class),
        resolve(PageImportService::class),
        resolve(MediaIngestService::class),
        resolve(SiteImportService::class),
        resolve(ImportSessionExecutorRegistry::class),
    );

    expect($session->refresh()->status)->toBe(ImportSessionStatus::Completed)
        ->and(data_get($session->result_summary, 'wordpress_media.imported_count'))->toBe(1)
        ->and(Page::query()->withoutGlobalScopes()->where('name', 'Resume page')->count())->toBe(1);
});

it('keeps the old address of a public post whose page arrives as a draft for somebody who may not publish', function (): void {
    // Bug caught: every draft was passed over, and nothing made the redirect on the day somebody published the page.
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->create();
    foreach (['ViewAny:Page', 'View:Page', 'Create:Page', 'Update:Page', CapellPermission::PublishPage->name()] as $right) {
        Permission::findOrCreate($right, 'web');
    }

    $role = Role::findOrCreate('page-writer', 'web');
    $role->syncPermissions(['ViewAny:Page', 'View:Page', 'Create:Page', 'Update:Page']);

    $writer = User::factory()->createOne();
    $writer->assignRoleForSite($site, $role);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    $this->actingAs($writer->refresh());
    $target = wordpressImportTarget($site, Layout::factory()->create(), Blueprint::factory()->page()->create());
    $post = static fn (int $id, string $name, string $status): string => <<<XML
        <item>
            <title>{$name}</title><link>https://example.test/old/{$id}/</link>
            <wp:post_id>{$id}</wp:post_id><wp:post_name>new-{$id}</wp:post_name><wp:post_type>post</wp:post_type><wp:status>{$status}</wp:status><wp:post_date>2026-05-01 12:00:00</wp:post_date>
        </item>
        XML;
    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-draft-address-');
    file_put_contents($path, '<?xml version="1.0" encoding="UTF-8" ?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Old site</title><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://example.test</wp:base_blog_url>'
        . $post(61, 'Public post', 'publish') . $post(62, 'Private post', 'private') . $post(63, 'Draft post', 'draft') . '</channel></rss>');

    // Redirects are never written inside a transaction, and RefreshDatabase holds the test in one.
    DB::commit();

    try {
        $session = ExecuteWordPressWxrImportAction::run($path, $target)->session->refresh();
    } finally {
        DB::beginTransaction();
        unlink($path);
    }

    $page = Page::query()->withoutGlobalScopes()->where('name', 'Public post')->firstOrFail();

    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and(PublishSentinel::isDraftValue($page->visible_from))->toBeTrue()
        ->and(data_get($session->result_summary, 'wordpress_permalink_redirects.created'))->toBe(1)
        ->and(RedirectRule::query()->where('source_url', '/old/61')->firstOrFail()->target_url)->toBe('/public-post')
        // Nobody outside could open these on the old site.
        ->and(RedirectRule::query()->whereIn('source_url', ['/old/62', '/old/63'])->exists())->toBeFalse();
});

function wordpressHoursExport(string $title, string $words, string $excerpt): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8" ?>
        <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:wp="http://wordpress.org/export/1.2/">
            <channel>
                <title>Old site</title><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://example.test</wp:base_blog_url>
                <item>
                    <title>{$title}</title>
                    <content:encoded><![CDATA[{$words} <img src="https://example.test/uploads/hours.png">]]></content:encoded>
                    <excerpt:encoded><![CDATA[{$excerpt}]]></excerpt:encoded>
                    <wp:post_id>71</wp:post_id><wp:post_name>hours</wp:post_name><wp:post_type>post</wp:post_type><wp:status>publish</wp:status>
                </item>
                <item>
                    <title>Picture</title><wp:post_id>72</wp:post_id><wp:post_type>attachment</wp:post_type><wp:post_parent>71</wp:post_parent>
                    <wp:attachment_url>https://example.test/uploads/hours.png</wp:attachment_url>
                </item>
            </channel>
        </rss>
        XML;
}

/** @param  list<string>  $updateFields */
function wordpressHoursImport(ExternalPageImportTargetData $target, string $export, array $updateFields = []): ImportSession
{
    $path = tempnam(sys_get_temp_dir(), 'capell-wxr-hours-');
    file_put_contents($path, $export);

    try {
        ExecuteWordPressWxrImportAction::run($path, $target, null, $updateFields);
    } catch (RuntimeException) {
        // The session says why.
    } finally {
        unlink($path);
    }

    return ImportSession::query()->latest('id')->firstOrFail();
}

it('never takes words an owner wrote before a retry for imported ones', function (string $field): void {
    // Bug caught: the retry recorded the owner's words as the import's, so the next --update-fields replaced them.
    $requests = 0;
    Http::swap(new Factory);
    Http::fake(function () use (&$requests): PromiseInterface {
        return ++$requests === 1 ? Http::response('', 503) : Http::response(wordpressTestImageBytes(), 200, ['Content-Type' => 'image/png']);
    });
    $target = wordpressImportTarget(Site::factory()->create(), Layout::factory()->create(), Blueprint::factory()->page()->create());
    $session = wordpressHoursImport($target, wordpressHoursExport('Hours', '<p>Open on Mondays.</p>', 'Mondays'));
    expect($session->status)->toBe(ImportSessionStatus::Failed);

    $page = Page::query()->withoutGlobalScopes()->where('site_id', $target->siteId)->sole();
    match ($field) {
        'title' => $page->forceFill(['name' => 'Written by the owner'])->save(),
        'content' => $page->translations()->sole()->forceFill(['content' => '<p>Written by the owner</p>'])->save(),
        default => $page->forceFill(['meta' => [...(array) $page->meta, 'excerpt' => 'Written by the owner']])->save(),
    };

    RetryImportSessionAction::run($session);
    expect($session->refresh()->status)->toBe(ImportSessionStatus::Completed, (string) $session->failure_reason);

    $update = wordpressHoursImport($target, wordpressHoursExport('Hours now', '<p>Open on Fridays.</p>', 'Fridays'), ['title', 'content', 'excerpt']);
    $stored = WordPressImportedFields::current($page->refresh());
    $expected = ['title' => 'Hours now', 'content' => 'Open on Fridays.', 'excerpt' => 'Fridays', $field => 'Written by the owner'];

    expect($update->status)->toBe(ImportSessionStatus::Completed, (string) $update->failure_reason)
        ->and(data_get($update->result_summary, 'wordpress_field_updates.pages.0.skipped'))->toBe([$field => 'edited'])
        ->and($stored['title'])->toBe($expected['title'])
        ->and($stored['content'])->toContain($expected['content'])
        ->and($stored['excerpt'])->toBe($expected['excerpt']);
})->with(['title', 'content', 'excerpt']);

it('does not count a busy page tree as a try of the picture', function (): void {
    // Bug caught: a picture that was fetched was named as one that did not come over.
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(wordpressTestImageBytes(), 200, ['Content-Type' => 'image/png'])]);
    $busy = true;
    Media::creating(static function () use (&$busy): void {
        throw_if($busy, PageTreeBusyException::class);
    });
    $target = wordpressImportTarget(Site::factory()->create(), Layout::factory()->create(), Blueprint::factory()->page()->create());
    $session = wordpressHoursImport($target, wordpressHoursExport('Hours', '<p>Open on Mondays.</p>', 'Mondays'));

    foreach (['first try', 'second try'] as $try) {
        expect($session->status)->toBe(ImportSessionStatus::Failed, $try)
            ->and(data_get($session->result_summary, 'wordpress_media.failed_urls', []))->toBe([]);
        $busy = $try === 'first try';
        rescue(static fn (): mixed => RetryImportSessionAction::run($session), report: false);
        $session->refresh();
    }

    expect($session->status)->toBe(ImportSessionStatus::Completed, (string) $session->failure_reason)
        ->and(data_get($session->result_summary, 'wordpress_media.imported_count'))->toBe(1);
});

function wordpressImportTarget(Site $site, Layout $layout, Blueprint $blueprint): ExternalPageImportTargetData
{
    return new ExternalPageImportTargetData(
        siteId: wordpressIntegerId($site->getKey()),
        layoutId: wordpressIntegerId($layout->getKey()),
        blueprintId: wordpressIntegerId($blueprint->getKey()),
        languageId: wordpressIntegerId($site->language_id),
    );
}

function wordpressIntegerId(mixed $identifier): int
{
    if (! is_int($identifier)) {
        throw new RuntimeException('Expected an integer identifier.');
    }

    return $identifier;
}

function wordpressTestImageBytes(): string
{
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);

    if (! is_string($bytes)) {
        throw new RuntimeException('Expected valid PNG fixture bytes.');
    }

    return $bytes;
}
