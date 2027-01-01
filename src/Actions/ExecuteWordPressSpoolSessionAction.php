<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Actions;

use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\Imports\ExecuteExternalPageImportAction;
use Capell\MigrationAssistant\Actions\SealImportRollbackProvenanceAction;
use Capell\MigrationAssistant\Data\ExternalImportPreview;
use Capell\MigrationAssistant\Data\ExternalImportReadResult;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Events\ImportCompleted;
use Capell\MigrationAssistant\Events\ImportCompleting;
use Capell\MigrationAssistant\Events\ImportFailed;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ExternalImportPreviewBuilder;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Support\ImportActor;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\MigrationAssistant\Support\ImportTarget;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/** @method static ImportExecutionReport run(ImportSession $session) */
final class ExecuteWordPressSpoolSessionAction
{
    use AsFake;
    use AsObject;

    public function handle(ImportSession $session): ImportExecutionReport
    {
        $actor = $this->actor($session->user_id);
        $authorizedTarget = ReauthorizeWordPressWxrSessionAction::run($session, $actor);

        return ImportActor::run($actor, fn (): ImportExecutionReport => $this->importInto($session, $authorizedTarget, $actor), $authorizedTarget->siteId);
    }

    private function importInto(ImportSession $session, ExternalPageImportTargetData $authorizedTarget, ?Authenticatable $actor): ImportExecutionReport
    {
        ImportTarget::mustBeOpen($session);
        $manifest = $this->wordpressManifest($session);
        $chunkPaths = $this->chunkPaths($manifest);
        $defaultPageAttributes = $authorizedTarget->pageAttributes();
        $siteId = is_numeric($defaultPageAttributes['site_id']) ? (int) $defaultPageAttributes['site_id'] : null;
        $disk = Storage::disk($this->diskName($manifest));
        $summary = $this->fromFirstFailure(is_array($session->result_summary) ? $session->result_summary : []);
        $checkpoint = is_array($summary['wordpress_checkpoint'] ?? null) ? $summary['wordpress_checkpoint'] : [];
        $nextChunkIndex = is_numeric($checkpoint['next_chunk_index'] ?? null) ? (int) $checkpoint['next_chunk_index'] : 0;
        $counter = count($chunkPaths);

        for ($chunkIndex = $nextChunkIndex; $chunkIndex < $counter; $chunkIndex++) {
            $rows = $this->readChunk($disk, $chunkPaths[$chunkIndex]);
            $summary = $this->markActiveChunk($session, $summary, $chunkIndex, count($chunkPaths));
            $readResult = new ExternalImportReadResult(
                sourceType: 'wordpress-wxr-spool',
                columns: array_keys(BuildWordPressImportPreviewAction::fieldMapping()),
                rows: $rows,
                metadata: is_array($manifest['metadata'] ?? null) ? $manifest['metadata'] : [],
                suggestedTarget: 'page',
            );
            $preview = ApplyWordPressPreviewIdempotencyAction::run(
                resolve(ExternalImportPreviewBuilder::class)->build(
                    $readResult,
                    BuildWordPressImportPreviewAction::fieldMapping(),
                ),
                $siteId,
            );
            $previewRows = [];
            foreach ($preview->rows as $row) {
                data_set($row, 'attributes.meta.wordpress.import_session_uuid', $session->uuid);
                $previewRows[] = $row;
            }
            /** @var list<array<string, mixed>> $previewRows */
            $preview = new ExternalImportPreview(
                target: $preview->target,
                creates: $preview->creates,
                skips: $preview->skips,
                rows: $previewRows,
                errors: $preview->errors,
            );
            $updateFields = $this->updateFields($manifest);
            if ($updateFields !== [] && $siteId !== null) {
                $summary = $this->mergeFieldUpdates(
                    $summary,
                    UpdateExistingWordPressPagesAction::run($rows, $siteId, $updateFields, $session),
                );
                // A retry finds these pages up to date, and still has to fetch their pictures.
                $session->forceFill(['result_summary' => $summary])->save();
            }
            $chunkResult = ExecuteExternalPageImportAction::run(
                preview: $preview,
                defaultPageAttributes: $defaultPageAttributes,
                existingSession: $session,
                finalize: false,
                actor: $actor,
                // Later, such as in a retry, the owner may have written on the page already.
                afterCreating: static fn (array $pageIds): int => RecordWordPressImportBaselineAction::run(
                    Page::query()->withoutGlobalScopes()->whereKey($pageIds)->get(),
                ),
            );
            $recoveredPageIds = ResolveWordPressImportedPageIdsAction::run($rows, $session, $siteId);
            $summary = $this->mergeChunkResult(
                $summary,
                $chunkResult->report,
                $preview->skips,
                $recoveredPageIds,
                $chunkIndex + 1,
                count($chunkPaths),
            );
            $session->forceFill(['result_summary' => $summary])->save();
        }

        $report = $this->reportFromSummary($summary);
        $parentUpdates = ImportTarget::write(
            $session,
            static fn (): int => ResolveWordPressParentPagesAction::run(array_values($report->createdPageIds)),
        );
        $persistedSummary = is_array($session->result_summary) ? $session->result_summary : [];
        $summary = [
            ...$persistedSummary,
            ...$report->toArray(),
        ];
        $summary['wordpress_checkpoint'] = [
            ...(is_array($session->result_summary['wordpress_checkpoint'] ?? null) ? $session->result_summary['wordpress_checkpoint'] : []),
            'next_chunk_index' => count($chunkPaths),
            'total_chunks' => count($chunkPaths),
            'active_chunk_index' => null,
            'parent_links_resolved' => $parentUpdates,
        ];

        $session->forceFill([
            'result_summary' => $summary,
            'failure_reason' => $report->isSuccess() ? null : implode(' / ', array_slice($report->errors, 0, 5)),
        ])->save();

        if (! $report->isSuccess()) {
            $reason = (string) $session->failure_reason;
            $session->forceFill([
                'status' => ImportSessionStatus::Failed,
                'executed_at' => now(),
            ])->save();

            // Pages created by earlier chunks stay in place when a later chunk fails, so their rollback
            // provenance is recorded once the failure itself is safely stored.
            try {
                $this->recordRollbackProvenance($session, $report);
            } catch (Throwable $throwable) {
                report($throwable);
            }

            // Earlier chunks recorded their pages before parent linking wrote them again.
            $this->sealRollbackProvenance($session);

            event(new ImportFailed($session, $reason));

            return $report;
        }

        // The pages are committed, so a provenance failure must not turn this into a failed import that hides
        // them from review. The session completes and records that its rollback report is missing.
        try {
            $this->recordRollbackProvenance($session, $report);
        } catch (Throwable $throwable) {
            report($throwable);
            $session->forceFill(['result_summary' => [...(is_array($session->result_summary) ? $session->result_summary : []), 'rollback_report_missing' => true]])->save();
        }

        // The steps that complete an import write to its pages too: pictures, words, categories and authors.
        ImportTarget::mustBeOpen($session);
        event(new ImportCompleting($session->refresh()));

        // The completing listeners and parent linking above write the imported pages again, so provenance is
        // brought up to their final state before the session is marked complete.
        $this->sealRollbackProvenance($session);

        $session->forceFill([
            'status' => ImportSessionStatus::Completed,
            'failure_reason' => null,
            'executed_at' => now(),
        ])->save();
        event(new ImportCompleted($session));
        $this->removeSpool($session, $disk);

        return $report;
    }

    /**
     * The files hold every draft and private post, and the authors' email addresses. Once everything is in, nothing reads
     * them again. A failed import keeps them for its retry.
     */
    private function removeSpool(ImportSession $session, Filesystem $disk): void
    {
        $directory = $session->working_dir;

        if (! is_string($directory) || $directory === '' || $session->source_package_path !== $directory . '/manifest.json') {
            return;
        }

        try {
            if ($disk->deleteDirectory($directory)) {
                $session->forceFill(['working_dir' => null, 'source_package_path' => null])->save();
            }
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    private function updateFields(array $manifest): array
    {
        $fields = $manifest['update_fields'] ?? [];

        return is_array($fields) ? array_values(array_filter($fields, is_string(...))) : [];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array{pages: list<array<string, mixed>>, updated_fields: int, edited_fields: int, unchanged_pages: int}  $updates
     * @return array<string, mixed>
     */
    private function mergeFieldUpdates(array $summary, array $updates): array
    {
        $previous = is_array($summary['wordpress_field_updates'] ?? null) ? $summary['wordpress_field_updates'] : [];
        $pages = is_array($previous['pages'] ?? null) ? $previous['pages'] : [];

        $written = array_column(array_filter($updates['pages'], static fn (array $page): bool => ($page['updated'] ?? []) !== []), 'page_id');
        // The completing steps fetch the pictures that the new words name.
        $summary['updated_page_ids'] = array_values(array_unique([...$this->ids($summary['updated_page_ids'] ?? []), ...$this->ids($written)], SORT_REGULAR));
        $summary['wordpress_field_updates'] = [
            'pages' => [...$pages, ...$updates['pages']],
            'updated_fields' => (is_int($previous['updated_fields'] ?? null) ? $previous['updated_fields'] : 0) + $updates['updated_fields'],
            'edited_fields' => (is_int($previous['edited_fields'] ?? null) ? $previous['edited_fields'] : 0) + $updates['edited_fields'],
            'unchanged_pages' => (is_int($previous['unchanged_pages'] ?? null) ? $previous['unchanged_pages'] : 0) + $updates['unchanged_pages'],
        ];

        return $summary;
    }

    private function recordRollbackProvenance(ImportSession $session, ImportExecutionReport $report): void
    {
        if ($report->createdPageIds !== []) {
            CreateImportRollbackReportAction::run($session, $report, merge: true);
        }
    }

    /** The pages are committed, so a sealing failure is reported rather than turned into a failed import. */
    private function sealRollbackProvenance(ImportSession $session): void
    {
        try {
            SealImportRollbackProvenanceAction::run($session);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /** @return array<string, mixed> */
    private function wordpressManifest(ImportSession $session): array
    {
        $manifest = is_array($session->manifest) ? $session->manifest : [];
        $wordpressManifest = is_array($manifest['wordpress_wxr'] ?? null) ? $manifest['wordpress_wxr'] : [];

        throw_unless(($wordpressManifest['format'] ?? null) === 'capell-wordpress-wxr-spool-v1', RuntimeException::class, 'Import session does not contain a supported WordPress spool manifest.');

        return $wordpressManifest;
    }

    /** @param array<string, mixed> $manifest
     * @return list<string>
     */
    private function chunkPaths(array $manifest): array
    {
        $chunkPaths = $manifest['chunk_paths'] ?? [];

        throw_unless(is_array($chunkPaths), RuntimeException::class, 'WordPress spool chunk paths are invalid.');

        return array_values(array_filter($chunkPaths, is_string(...)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readChunk(Filesystem $disk, string $chunkPath): array
    {
        throw_unless($disk->exists($chunkPath), RuntimeException::class, sprintf('WordPress spool chunk [%s] is missing.', $chunkPath));
        $contents = $disk->get($chunkPath);
        throw_unless(is_string($contents), RuntimeException::class, sprintf('WordPress spool chunk [%s] could not be read.', $chunkPath));
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        throw_unless(is_array($decoded), RuntimeException::class, sprintf('WordPress spool chunk [%s] is invalid.', $chunkPath));

        $rows = [];

        foreach ($decoded as $row) {
            if (! is_array($row)) {
                continue;
            }

            $normalized = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $normalized[$key] = $value;
                }
            }

            $rows[] = $normalized;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function markActiveChunk(ImportSession $session, array $summary, int $chunkIndex, int $totalChunks): array
    {
        $checkpoint = is_array($summary['wordpress_checkpoint'] ?? null) ? $summary['wordpress_checkpoint'] : [];
        $checkpoint['active_chunk_index'] = $chunkIndex;
        $checkpoint['total_chunks'] = $totalChunks;
        $summary['wordpress_checkpoint'] = $checkpoint;
        $session->forceFill(['result_summary' => $summary])->save();

        return $summary;
    }

    /**
     * A retry starts at the first part of the file that did not come over whole, and its old errors no longer count.
     * Pages that did come over are found by their number on the old site and left as they are.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function fromFirstFailure(array $summary): array
    {
        $checkpoint = is_array($summary['wordpress_checkpoint'] ?? null) ? $summary['wordpress_checkpoint'] : [];

        if (! is_int($checkpoint['first_failed_chunk_index'] ?? null)) {
            return $summary;
        }

        $checkpoint['next_chunk_index'] = $checkpoint['first_failed_chunk_index'];
        $checkpoint['first_failed_chunk_index'] = null;

        return [...$summary, 'errors' => [], 'structured_errors' => [], 'wordpress_checkpoint' => $checkpoint];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<int|string>  $recoveredPageIds
     * @return array<string, mixed>
     */
    private function mergeChunkResult(
        array $summary,
        ImportExecutionReport $chunkReport,
        int $previewSkips,
        array $recoveredPageIds,
        int $nextChunkIndex,
        int $totalChunks,
    ): array {
        $createdPageIds = array_values(array_unique([
            ...$this->ids($summary['created_page_ids'] ?? []),
            ...$chunkReport->createdPageIds,
            ...$recoveredPageIds,
        ], SORT_REGULAR));
        $errors = array_values(array_merge($this->strings($summary['errors'] ?? []), $chunkReport->errors));
        $structuredErrors = array_values(array_merge(
            $this->structuredErrors($summary['structured_errors'] ?? null),
            $chunkReport->structuredErrors,
        ));
        $checkpoint = is_array($summary['wordpress_checkpoint'] ?? null) ? $summary['wordpress_checkpoint'] : [];

        return [
            ...$summary,
            'pages_created' => count($createdPageIds),
            'pages_skipped' => $this->integer($summary['pages_skipped'] ?? null) + $chunkReport->pagesSkipped + $previewSkips,
            'page_urls_created' => $this->integer($summary['page_urls_created'] ?? null) + $chunkReport->pageUrlsCreated,
            'media_reassigned' => $this->integer($summary['media_reassigned'] ?? null) + $chunkReport->mediaReassigned,
            'created_page_ids' => $createdPageIds,
            'created_site_ids' => [],
            'created_site_domain_ids' => [],
            'errors' => $errors,
            'structured_errors' => $structuredErrors,
            'notes' => array_values(array_unique([...ImportNotes::from($summary), ...$chunkReport->notes])),
            'wordpress_checkpoint' => [
                ...$checkpoint,
                'next_chunk_index' => $nextChunkIndex,
                'first_failed_chunk_index' => $checkpoint['first_failed_chunk_index'] ?? ($chunkReport->errors === [] ? null : $nextChunkIndex - 1),
                'total_chunks' => $totalChunks,
                'active_chunk_index' => null,
            ],
        ];
    }

    /** @param array<string, mixed> $summary */
    private function reportFromSummary(array $summary): ImportExecutionReport
    {
        return new ImportExecutionReport(
            pagesCreated: count($this->ids($summary['created_page_ids'] ?? [])),
            pagesSkipped: $this->integer($summary['pages_skipped'] ?? null),
            createdPageIds: $this->ids($summary['created_page_ids'] ?? []),
            errors: $this->strings($summary['errors'] ?? []),
            pageUrlsCreated: $this->integer($summary['page_urls_created'] ?? null),
            mediaReassigned: $this->integer($summary['media_reassigned'] ?? null),
            structuredErrors: $this->structuredErrors($summary['structured_errors'] ?? null),
            updatedPageIds: $this->ids($summary['updated_page_ids'] ?? []),
            notes: ImportNotes::from($summary),
        );
    }

    /** @return list<int|string> */
    private function ids(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, static fn (mixed $id): bool => is_int($id) || is_string($id)))
            : [];
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private function integer(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    /** @return list<array{entry: string, phase: string, message: string}> */
    private function structuredErrors(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $errors = [];

        foreach ($value as $error) {
            if (! is_array($error) || ! is_string($error['entry'] ?? null) || ! is_string($error['phase'] ?? null) || ! is_string($error['message'] ?? null)) {
                continue;
            }

            $errors[] = [
                'entry' => $error['entry'],
                'phase' => $error['phase'],
                'message' => $error['message'],
            ];
        }

        return $errors;
    }

    private function actor(mixed $identifier): ?Authenticatable
    {
        $modelClass = config('auth.providers.users.model');

        if ((! is_int($identifier) && ! is_string($identifier)) || ! is_string($modelClass) || ! is_a($modelClass, Model::class, true)) {
            return null;
        }

        $actor = $modelClass::query()->find($identifier);

        return $actor instanceof Authenticatable ? $actor : null;
    }

    /** @param array<string, mixed> $manifest */
    private function diskName(array $manifest): string
    {
        $disk = $manifest['disk'] ?? config('migration-assistant.disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }
}
