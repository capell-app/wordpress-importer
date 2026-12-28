<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Actions;

use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Contracts\PageDraftCopier;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImporterRights;
use Capell\MigrationAssistant\Support\ImportTarget;
use Capell\WordPressImporter\Support\WordPressImportedFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Re-imports chosen fields onto pages a previous WordPress import created.
 *
 * A field is updated only when the export changed it since the last import and nobody has edited it on the
 * page since. A field an editor changed is reported and left alone, as is any page imported before the
 * import recorded what it stored. Title, content and excerpt can be updated; the address and the publication
 * state are editorial decisions and a re-import never changes them. Each update is saved as an ordinary page
 * save, so the page revision history holds the previous value.
 *
 * An import that goes to a draft changes a copy of the page there, and visitors keep reading the page as it is until
 * the draft is published. A text that is not public on the old site is never put on a page that is public here.
 *
 * @method static array<string, mixed> run(list<array<string, mixed>> $rows, int $siteId, list<string> $fields, ImportSession $session)
 */
final class UpdateExistingWordPressPagesAction
{
    use AsFake;
    use AsObject;

    /** @var array<string, string> field => export row column */
    private const array ROW_COLUMNS = ['title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt'];

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $fields
     * @return array{pages: list<array<string, mixed>>, updated_fields: int, edited_fields: int, unchanged_pages: int}
     */
    public function handle(array $rows, int $siteId, array $fields, ImportSession $session): array
    {
        $fields = array_values(array_intersect(WordPressImportedFields::FIELDS, $fields));
        $report = ['pages' => [], 'updated_fields' => 0, 'edited_fields' => 0, 'unchanged_pages' => 0];

        if ($fields === []) {
            return $report;
        }

        foreach ($rows as $row) {
            $identity = is_string($row['source_identity'] ?? null) ? $row['source_identity'] : '';
            $sourceKey = is_string($row['source_key'] ?? null) ? $row['source_key'] : '';
            if ($identity === '' || $sourceKey === '') {
                continue;
            }

            // One short transaction for each page: the draft must still be open, and stays so until the page is stored.
            $result = ImportTarget::write($session, fn (): ?array => $this->updateRow($row, $siteId, $identity, $sourceKey, $fields));
            if ($result === null) {
                continue;
            }

            $report['updated_fields'] += count($result['updated']);
            $report['edited_fields'] += count(array_filter($result['skipped'], static fn (string $reason): bool => $reason === 'edited'));
            if ($result['updated'] === [] && $result['skipped'] === []) {
                $report['unchanged_pages']++;

                continue;
            }

            $report['pages'][] = ['page_id' => $result['page_id'], 'source_identity' => $identity, 'updated' => $result['updated'], 'skipped' => $result['skipped']];
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $fields
     * @return array{page_id: mixed, updated: list<string>, skipped: array<string, string>}|null
     */
    private function updateRow(array $row, int $siteId, string $identity, string $sourceKey, array $fields): ?array
    {
        $imported = static fn (Builder $pages): Builder => $pages
            ->where('site_id', $siteId)
            ->where('meta->wordpress->source_identity', $identity)
            ->where('meta->wordpress->source_key', $sourceKey);
        // The page as this import sees it: the copy in its own draft, else the page itself.
        $page = $imported(Page::query())->first();

        if ($page instanceof Page) {
            return $this->updatePage($page, $row, $fields);
        }

        $elsewhere = ImportTarget::withoutDiscarded($imported(Page::query()->withoutGlobalScopes()))->whereNull('deleted_at')->first();

        return $elsewhere instanceof Page
            ? ['page_id' => $elsewhere->getKey(), 'updated' => [], 'skipped' => array_fill_keys($fields, 'in_another_draft')]
            : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $fields
     * @return array{page_id: mixed, updated: list<string>, skipped: array<string, string>}
     */
    private function updatePage(Page $page, array $row, array $fields): array
    {
        $meta = is_array($page->meta) ? $page->meta : [];
        $wordpress = is_array($meta['wordpress'] ?? null) ? $meta['wordpress'] : [];
        $sourceHashes = is_array($wordpress['field_hashes'] ?? null) ? $wordpress['field_hashes'] : [];
        $storedHashes = is_array($wordpress['stored_hashes'] ?? null) ? $wordpress['stored_hashes'] : [];
        $currentHashes = WordPressImportedFields::hashes($page);
        $incoming = [];
        $updated = [];
        $skipped = [];

        foreach ($fields as $field) {
            $value = is_string($row[self::ROW_COLUMNS[$field]] ?? null) ? $row[self::ROW_COLUMNS[$field]] : '';
            $incomingHash = hash('sha256', $value);

            if (($sourceHashes[$field] ?? null) === $incomingHash) {
                continue;
            }

            if (! is_string($storedHashes[$field] ?? null)) {
                $skipped[$field] = 'no_baseline';

                continue;
            }

            if ($storedHashes[$field] !== $currentHashes[$field]) {
                $skipped[$field] = 'edited';

                continue;
            }

            $incoming[$field] = $value;
            $updated[] = $field;
        }

        if ($incoming === []) {
            return ['page_id' => $page->getKey(), 'updated' => [], 'skipped' => $skipped];
        }

        $refused = $this->refusal($page, $row);
        $target = $refused === null ? $this->draftOf($page) : null;

        if (! $target instanceof Page) {
            return ['page_id' => $page->getKey(), 'updated' => [], 'skipped' => [...$skipped, ...array_fill_keys($updated, $refused ?? 'in_another_draft')]];
        }

        $this->apply($target, $incoming);

        $meta = is_array($target->refresh()->meta) ? $target->meta : [];
        $wordpress = is_array($meta['wordpress'] ?? null) ? $meta['wordpress'] : [];

        if (array_key_exists('content', $incoming)) {
            // New content may point at images still on the old site; the last step of the import fetches them.
            $wordpress['attachments'] = is_array($row['attachments'] ?? null) ? $row['attachments'] : [];
            $wordpress['media_urls'] = is_array($row['media_urls'] ?? null) ? $row['media_urls'] : [];
        }

        $now = WordPressImportedFields::hashes($target);

        // Only what this import wrote. The record of a field that an editor changed has to keep saying so.
        foreach ($incoming as $field => $value) {
            $sourceHashes[$field] = hash('sha256', $value);
            $storedHashes[$field] = $now[$field];
        }

        $wordpress['field_hashes'] = $sourceHashes;
        $wordpress['stored_hashes'] = $storedHashes;
        $meta['wordpress'] = $wordpress;
        $target->forceFill(['meta' => $meta])->saveQuietly();

        return ['page_id' => $target->getKey(), 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Why the new words may not go on this page, or null when they may.
     *
     * @param  array<string, mixed>  $row
     */
    private function refusal(Page $page, array $row): ?string
    {
        // The post was taken back, or got a password, on the old site after it came here.
        if (($row['post_status'] ?? null) !== 'publish' && ! PublishSentinel::isDraftValue($page->visible_from)) {
            return 'not_public';
        }

        if (! Gate::allows('update', $page)) {
            return 'not_allowed';
        }

        return ! PublishSentinel::isDraftValue($page->visible_from) && resolve(ImporterRights::class)->needsReview($page)
            ? 'needs_review'
            : null;
    }

    /** The page to write to: the copy in the draft that this import goes to, or null when another draft holds one. */
    private function draftOf(Page $page): ?Page
    {
        if (! app()->bound(PageDraftCopier::class)) {
            return $page;
        }

        try {
            return resolve(PageDraftCopier::class)->copyFor($page) ?? $page;
        } catch (LogicException) {
            return null;
        }
    }

    /**
     * @param  array<string, string>  $incoming
     */
    private function apply(Page $page, array $incoming): void
    {
        $meta = is_array($page->meta) ? $page->meta : [];
        $translation = $page->translations()->orderBy('id')->first();

        if (array_key_exists('title', $incoming)) {
            $page->name = $incoming['title'];
            $translation?->forceFill(['title' => $incoming['title']])->save();
        }

        if (array_key_exists('content', $incoming)) {
            $meta['content'] = $incoming['content'];
            $translation?->forceFill(['content' => $incoming['content']])->save();
        }

        if (array_key_exists('excerpt', $incoming)) {
            $meta['excerpt'] = $incoming['excerpt'];
        }

        $page->forceFill(['meta' => $meta])->save();
    }
}
