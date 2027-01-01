<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Actions;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Exceptions\OutboundRequestRefusedException;
use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Capell\MigrationAssistant\Actions\StoreImportedMediaAction;
use Capell\MigrationAssistant\Exceptions\ImportExecutionAuthorizationException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\MigrationAssistant\Support\ImportTarget;
use Capell\WordPressImporter\Enums\WordPressMediaFailure;
use Capell\WordPressImporter\Support\WordPressImportedFields;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Brings the pictures of imported pages to this site and points their words at the copies.
 *
 * A file that can never come over, such as a PDF or an address that is gone, is named in the result and the import goes
 * on without it. An address that did not answer this time gets one more try before it counts as such a file.
 *
 * @method static int run(iterable<array-key, mixed> $pages, ?ImportSession $session = null)
 */
final class ImportWordPressMediaForPagesAction
{
    use AsFake;
    use AsObject;

    private const string COLLECTION = 'wordpress-import';

    private const int TRIES = 2;

    private const int NAMED_FILES = 20;

    /** Any other port would let an export make this server knock on doors of its choice. */
    private const array PORTS = [80, 443];

    /**
     * @param  iterable<array-key, mixed>  $pages
     */
    public function handle(iterable $pages, ?ImportSession $session = null): int
    {
        $imported = 0;
        $pending = 0;
        $leftOut = [];

        foreach ($pages as $page) {
            if (! $page instanceof Page) {
                continue;
            }

            $imported += $this->importForPage($page, $session, $pending, $leftOut);
        }

        $this->nameWhatIsLeftOut($session, $leftOut);

        if ($session instanceof ImportSession && $pending > 0) {
            throw new RuntimeException(sprintf(
                'WordPress media import has %d pending download(s); retry the import session to resume.',
                $pending,
            ));
        }

        return $imported;
    }

    /** @param list<string> $leftOut */
    private function importForPage(Page $page, ?ImportSession $session, int &$pending, array &$leftOut): int
    {
        $wordpress = $this->wordpressDetails($page);
        $mediaUrls = $this->mediaUrls($wordpress);

        if ($mediaUrls === []) {
            return 0;
        }

        $importedMedia = $this->importedMedia($wordpress);
        $newlyImported = 0;

        foreach ($mediaUrls as $mediaUrl) {
            if (in_array($mediaUrl, array_column($importedMedia, 'source_url'), true)) {
                $this->recordMediaCheckpoint($session, $page, $mediaUrl, null, newlyImported: false);

                continue;
            }

            if ($this->isGivenUp($session, $page, $mediaUrl)) {
                $leftOut[] = $this->describeFile($page, $mediaUrl);

                continue;
            }

            // A command has nobody to press retry for it, so it asks as often as it ever will and then goes on.
            do {
                $stored = $this->fetchAndStore($page, $session, $mediaUrl, $importedMedia);

                if (! $stored instanceof WordPressMediaFailure) {
                    break;
                }

                $this->recordMediaCheckpoint($session, $page, $mediaUrl, $stored, newlyImported: false);
            } while ($session instanceof ImportSession && config()->boolean('wordpress-importer.media.try_again_now', false) && ! $this->isGivenUp($session, $page, $mediaUrl));

            if ($stored instanceof WordPressMediaFailure) {
                if ($session instanceof ImportSession && ! $this->isGivenUp($session, $page, $mediaUrl)) {
                    $pending++;
                } else {
                    $leftOut[] = $this->describeFile($page, $mediaUrl);
                }

                continue;
            }

            $importedMedia = $stored;
            $newlyImported++;
            $this->recordMediaCheckpoint($session, $page, $mediaUrl, null, newlyImported: true);
        }

        $this->write($session, fn () => $this->pointAtCopies($page, $importedMedia));

        if (array_diff($mediaUrls, array_column($importedMedia, 'source_url')) === []) {
            $this->recordCompletedPageCheckpoint($session, $page);
        }

        return $newlyImported;
    }

    /**
     * @param  list<array{source_url: string, media_url: string}>  $importedMedia
     * @return list<array{source_url: string, media_url: string}>|WordPressMediaFailure
     */
    private function fetchAndStore(Page $page, ?ImportSession $session, string $mediaUrl, array $importedMedia): array|WordPressMediaFailure
    {
        $temporaryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'capell-wp-media-' . Str::random(32);

        try {
            $failure = $this->download($mediaUrl, $temporaryPath);

            // Asked again for each picture: fetching takes long, and somebody may have approved the workspace meanwhile.
            return $failure ?? $this->write($session, function () use ($page, $mediaUrl, $temporaryPath, $importedMedia): array {
                // The owner may have changed its details since the page was read.
                $page->refresh();
                $collection = $this->collectionFor($page, $mediaUrl, $this->wordpressDetails($page));
                $media = $this->attach($page, $mediaUrl, $collection, $temporaryPath);

                // The same file already imported from the post body is reused rather than stored twice, so it is copied
                // into the page image instead of being moved out of the body it still illustrates.
                if ($collection === MediaCollectionEnum::Image->value && $media instanceof Media && $media->collection_name !== $collection) {
                    $media->copy($page, $collection);
                }

                $importedMedia[] = ['source_url' => $mediaUrl, 'media_url' => $media->getFullUrl()];
                $this->storeDetails($page, ['imported_media' => $importedMedia]);

                return $importedMedia;
            });
        } catch (ImportExecutionAuthorizationException|PageTreeBusyException $exception) {
            // Says nothing about the file, so it is not one of its tries.
            throw $exception;
        } catch (OutboundRequestRefusedException $exception) {
            if ($exception->reason === OutboundRequestRefusedException::REASON_SIZE) {
                $this->logOversizedMedia($mediaUrl, null);

                return WordPressMediaFailure::Unusable;
            }

            Log::warning('WordPress media import attachment failed.', [
                ...$this->failureContext($mediaUrl),
                'exception' => $exception::class,
                'reason' => $exception->reason,
            ]);

            return $exception->reason === OutboundRequestRefusedException::REASON_UNRESOLVED
                ? WordPressMediaFailure::Unreachable
                : WordPressMediaFailure::Unusable;
        } catch (Throwable $throwable) {
            Log::warning('WordPress media import attachment failed.', [
                ...$this->failureContext($mediaUrl),
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);

            return $throwable instanceof InvalidArgumentException ? WordPressMediaFailure::Unusable : WordPressMediaFailure::Unreachable;
        } finally {
            File::delete($temporaryPath);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    private function write(?ImportSession $session, Closure $write): mixed
    {
        return $session instanceof ImportSession ? ImportTarget::write($session, $write) : $write();
    }

    /**
     * Once for each page, after its pictures are here. A text that was imported again can name a picture that came with
     * the first import, so every picture counts and not only the new ones.
     *
     * @param  list<array{source_url: string, media_url: string}>  $importedMedia
     */
    private function pointAtCopies(Page $page, array $importedMedia): void
    {
        $copies = array_filter(array_column($importedMedia, 'media_url', 'source_url'), static fn (string $copy): bool => $copy !== '');

        if ($copies === []) {
            return;
        }

        $page->refresh();
        $before = WordPressImportedFields::hashes($page)['content'];
        $this->replaceInWords($page, $copies);

        $meta = is_array($page->getAttribute('meta')) ? $page->getAttribute('meta') : [];

        if (is_string($meta['content'] ?? null)) {
            $meta['content'] = strtr($meta['content'], $copies);
        }

        // Its own change is not an editor's, so a later import may still update this text.
        if (data_get($meta, 'wordpress.stored_hashes.content') === $before) {
            $after = (clone $page)->forceFill(['meta' => $meta]);
            data_set($meta, 'wordpress.stored_hashes.content', WordPressImportedFields::hashes($after)['content']);
        }

        $page->forceFill(['meta' => $meta])->save();
    }

    /**
     * Visitors read the page's words in each language. Saved without events, because an ordinary save works out the
     * page's address anew.
     *
     * @param  array<string, string>  $copies  address on the old site => address of the copy here
     */
    private function replaceInWords(Page $page, array $copies): void
    {
        foreach ($page->translations()->get() as $translation) {
            $words = $translation->getAttribute('content');

            if (is_string($words) && strtr($words, $copies) !== $words) {
                $translation->forceFill(['content' => strtr($words, $copies)])->saveQuietly();
            }
        }
    }

    /** @return array<string, mixed> */
    private function wordpressDetails(Page $page): array
    {
        $wordpress = data_get($page->getAttribute('meta'), 'wordpress');

        return is_array($wordpress) ? $wordpress : [];
    }

    /** @param  array<string, mixed>  $details */
    private function storeDetails(Page $page, array $details): void
    {
        $meta = is_array($page->getAttribute('meta')) ? $page->getAttribute('meta') : [];
        $meta['wordpress'] = [...$this->wordpressDetails($page), ...$details];

        $page->forceFill(['meta' => $meta])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $wordpress
     * @return list<array{source_url: string, media_url: string}>
     */
    private function importedMedia(array $wordpress): array
    {
        $imported = [];

        foreach (Arr::wrap($wordpress['imported_media'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['source_url'] ?? null) && is_string($entry['media_url'] ?? null)) {
                $imported[] = ['source_url' => $entry['source_url'], 'media_url' => $entry['media_url']];
            }
        }

        return $imported;
    }

    /**
     * A post's featured image becomes the page's image, unless the page already has one an editor chose. Every
     * other file stays with the import.
     *
     * @param  array<string, mixed>  $wordpress
     */
    private function collectionFor(Page $page, string $mediaUrl, array $wordpress): string
    {
        if (($wordpress['thumbnail_media_url'] ?? null) === $mediaUrl && ! $page->image()->exists()) {
            return MediaCollectionEnum::Image->value;
        }

        return self::COLLECTION;
    }

    /**
     * @param  array<string, mixed>  $wordpress
     * @return list<string>
     */
    private function mediaUrls(array $wordpress): array
    {
        $urls = Arr::wrap($wordpress['media_urls'] ?? []);

        if (is_string($wordpress['featured_media_url'] ?? null)) {
            $urls[] = $wordpress['featured_media_url'];
        }

        if (is_string($wordpress['thumbnail_media_url'] ?? null)) {
            $urls[] = $wordpress['thumbnail_media_url'];
        }

        return array_values(array_unique(array_filter(
            $urls,
            static fn (mixed $url): bool => is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false,
        )));
    }

    /** Null when a picture is at the path now. */
    private function download(string $mediaUrl, string $temporaryPath): ?WordPressMediaFailure
    {
        $this->refuseUnfetchable($mediaUrl);

        // The guarded client resolves the host once, refuses it unless every
        // address is public, pins the connection to the checked address,
        // refuses redirects and aborts the transfer past the byte limit.
        $response = OutboundHttp::guarded(new OutboundHttpPolicy(
            schemes: ['https', 'http'],
            ports: self::PORTS,
            maxBytes: $this->maximumMediaBytes(),
            connectTimeoutSeconds: min(10, $this->timeoutSeconds()),
            timeoutSeconds: $this->timeoutSeconds(),
        ))
            ->withOptions(['sink' => $temporaryPath])
            ->get($mediaUrl);

        if (! $response->successful()) {
            Log::warning('WordPress media import download failed.', [
                ...$this->failureContext($mediaUrl),
                'status' => $response->status(),
            ]);

            return in_array($response->status(), [408, 425, 429], true) || $response->serverError()
                ? WordPressMediaFailure::Unreachable
                : WordPressMediaFailure::Unusable;
        }

        $contentLength = $response->header('Content-Length');

        if (is_numeric($contentLength) && (int) $contentLength > $this->maximumMediaBytes()) {
            $this->logOversizedMedia($mediaUrl, (int) $contentLength);

            return WordPressMediaFailure::Unusable;
        }

        if (! File::exists($temporaryPath) || File::size($temporaryPath) === 0) {
            $body = $response->body();

            if ($body === '') {
                Log::warning('WordPress media import download failed.', [
                    ...$this->failureContext($mediaUrl),
                    'status' => $response->status(),
                    'empty_body' => true,
                ]);

                return WordPressMediaFailure::Unreachable;
            }

            if (strlen($body) > $this->maximumMediaBytes()) {
                $this->logOversizedMedia($mediaUrl, strlen($body));

                return WordPressMediaFailure::Unusable;
            }

            File::put($temporaryPath, $body);
        }

        if (File::size($temporaryPath) > $this->maximumMediaBytes()) {
            $this->logOversizedMedia($mediaUrl, File::size($temporaryPath));

            return WordPressMediaFailure::Unusable;
        }

        // capell-security-scan: local-stream reads the temporary file the download was written to
        $imageInfo = @getimagesize($temporaryPath);
        $detectedMime = is_array($imageInfo) ? $imageInfo['mime'] : null;
        if (! in_array($detectedMime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true)) {
            Log::warning('WordPress media import rejected non-image content.', [
                ...$this->failureContext($mediaUrl),
                'detected_mime' => $detectedMime ?? 'unknown',
            ]);

            return WordPressMediaFailure::Unusable;
        }

        return null;
    }

    private function attach(Page $page, string $mediaUrl, string $collection, string $temporaryPath): MediaContract
    {
        // capell-security-scan: local-stream reads the temporary file the download was written to
        $stream = fopen($temporaryPath, 'rb');
        throw_unless(is_resource($stream), RuntimeException::class, 'Failed to read downloaded WordPress media.');

        try {
            $checksum = hash_file('sha256', $temporaryPath);
            throw_unless(is_string($checksum), RuntimeException::class, 'Failed to checksum downloaded WordPress media.');

            return (new StoreImportedMediaAction)->handle(
                $stream,
                $this->fileName($mediaUrl),
                'sha256-' . $checksum,
                File::size($temporaryPath),
                $page,
                $collection,
            );
        } finally {
            fclose($stream);
        }
    }

    private function checkpointKey(Page $page, string $mediaUrl): string
    {
        $pageKey = $page->getKey();

        return (is_int($pageKey) || is_string($pageKey) ? (string) $pageKey : 'unknown') . ':' . hash('sha256', $mediaUrl);
    }

    /** Whether an earlier try, or this one, settled that this file does not come over. */
    private function isGivenUp(?ImportSession $session, Page $page, string $mediaUrl): bool
    {
        return data_get($session?->result_summary, ['wordpress_media', 'failed_urls', $this->checkpointKey($page, $mediaUrl), 'given_up']) === true;
    }

    private function describeFile(Page $page, string $mediaUrl): string
    {
        $path = parse_url($mediaUrl, PHP_URL_PATH);

        return Str::limit(is_string($path) ? rawurldecode(basename($path)) : '', 80) . ' (' . Str::limit((string) $page->name, 80) . ')';
    }

    /**
     * The page still links to these files on the old site, so whoever imported has to know them.
     *
     * @param  list<string>  $files
     */
    private function nameWhatIsLeftOut(?ImportSession $session, array $files): void
    {
        if (! $session instanceof ImportSession || $files === []) {
            return;
        }

        $files = array_values(array_unique($files));
        $named = implode(', ', array_slice($files, 0, self::NAMED_FILES));
        $more = count($files) - self::NAMED_FILES;
        $note = (string) __('capell-wordpress-importer::commands.import.files_left_out', [
            'files' => $more > 0
                ? (string) __('migration-assistant::imports.notes.and_more', ['pages' => $named, 'count' => $more])
                : $named,
        ]);
        $summary = is_array($session->result_summary) ? $session->result_summary : [];
        $summary['notes'] = array_values(array_unique([...ImportNotes::from($summary), $note]));
        $session->forceFill(['result_summary' => $summary])->save();
    }

    private function recordMediaCheckpoint(
        ?ImportSession $session,
        Page $page,
        string $mediaUrl,
        ?WordPressMediaFailure $failure,
        bool $newlyImported,
    ): void {
        if (! $session instanceof ImportSession) {
            return;
        }

        $summary = is_array($session->result_summary) ? $session->result_summary : [];
        $checkpoint = is_array($summary['wordpress_media'] ?? null) ? $summary['wordpress_media'] : [];
        $failedUrls = is_array($checkpoint['failed_urls'] ?? null) ? $checkpoint['failed_urls'] : [];
        $checkpointKey = $this->checkpointKey($page, $mediaUrl);

        if (! $failure instanceof WordPressMediaFailure) {
            unset($failedUrls[$checkpointKey]);
        } else {
            $earlierTries = data_get($failedUrls, [$checkpointKey, 'tries']);
            $tries = (is_int($earlierTries) ? $earlierTries : 0) + 1;
            $failedUrls[$checkpointKey] = [
                'page_id' => $page->getKey(),
                'source_hash' => hash('sha256', $mediaUrl),
                'tries' => $tries,
                'given_up' => $failure === WordPressMediaFailure::Unusable || $tries >= self::TRIES,
            ];
        }

        $checkpoint['failed_urls'] = $failedUrls;

        if ($newlyImported) {
            $importedCount = $checkpoint['imported_count'] ?? 0;
            $checkpoint['imported_count'] = (is_int($importedCount) ? $importedCount : 0) + 1;
        }

        $summary['wordpress_media'] = $checkpoint;
        $session->forceFill(['result_summary' => $summary])->save();
    }

    private function recordCompletedPageCheckpoint(?ImportSession $session, Page $page): void
    {
        if (! $session instanceof ImportSession) {
            return;
        }

        $summary = is_array($session->result_summary) ? $session->result_summary : [];
        $checkpoint = is_array($summary['wordpress_media'] ?? null) ? $summary['wordpress_media'] : [];
        $completedPageIds = is_array($checkpoint['completed_page_ids'] ?? null) ? $checkpoint['completed_page_ids'] : [];
        $completedPageIds[] = $page->getKey();
        $checkpoint['completed_page_ids'] = array_values(array_unique($completedPageIds, SORT_REGULAR));
        $summary['wordpress_media'] = $checkpoint;
        $session->forceFill(['result_summary' => $summary])->save();
    }

    /** @param int|null $bytes null when the transfer was stopped before its size was known */
    private function logOversizedMedia(string $mediaUrl, ?int $bytes): void
    {
        Log::warning('WordPress media import download exceeded the configured size limit.', [
            ...$this->failureContext($mediaUrl),
            'bytes' => $bytes,
            'max_bytes' => $this->maximumMediaBytes(),
        ]);
    }

    private function timeoutSeconds(): int
    {
        $configured = config('wordpress-importer.media.timeout_seconds', 20);

        return is_numeric($configured) ? max(1, (int) $configured) : 20;
    }

    private function maximumMediaBytes(): int
    {
        $configured = config('wordpress-importer.media.max_bytes', 50 * 1024 * 1024);

        return is_numeric($configured) ? max(1, (int) $configured) : 50 * 1024 * 1024;
    }

    /**
     * @return array{url_host: string|null, url_path: string|null}
     */
    private function failureContext(string $mediaUrl): array
    {
        $parts = parse_url($mediaUrl);

        return [
            'url_host' => is_array($parts) && is_string($parts['host'] ?? null) ? strtolower($parts['host']) : null,
            'url_path' => is_array($parts) && is_string($parts['path'] ?? null) ? $parts['path'] : null,
        ];
    }

    /**
     * Host-label refusal happens here because "localhost" may never be fetched, whatever a resolver answers.
     */
    private function refuseUnfetchable(string $url): void
    {
        $parts = parse_url($url);

        throw_if(! is_array($parts), InvalidArgumentException::class, 'WordPress media URL must be an absolute HTTP URL.');

        $scheme = is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : null;
        $host = is_string($parts['host'] ?? null) ? strtolower($parts['host']) : null;

        throw_if(! in_array($scheme, ['https', 'http'], true) || $host === null || $host === '', InvalidArgumentException::class, 'WordPress media URL must be an absolute HTTP URL.');
        throw_if($this->isPrivateHostLabel($host), InvalidArgumentException::class, 'WordPress media URL host is not allowed.');
    }

    private function isPrivateHostLabel(string $host): bool
    {
        return in_array($host, ['localhost', 'localhost.localdomain'], true) || str_ends_with($host, '.localhost');
    }

    private function fileName(string $mediaUrl): string
    {
        $path = parse_url($mediaUrl, PHP_URL_PATH);
        $basename = is_string($path) ? basename($path) : '';

        return $basename !== '' && str_contains($basename, '.')
            ? $basename
            : Str::uuid()->toString() . '.bin';
    }
}
