<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Console\Commands;

use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Exceptions\ImportExecutionAuthorizationException;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\WordPressImporter\Actions\BuildWordPressImportPreviewAction;
use Capell\WordPressImporter\Actions\ExecuteWordPressWxrImportAction;
use Capell\WordPressImporter\Support\WordPressImportedFields;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ImportWordPressWxrCommand extends Command
{
    private const int NAMES_SHOWN = 20;

    protected $signature = 'wordpress-importer:import
        {path : Absolute or relative path to the WordPress WXR export}
        {--json : Output the parsed Migration Assistant preview (or execution result) as JSON}
        {--execute : Execute the WXR preview into Capell pages, page URLs, media, and redirects}
        {--site-id= : Target Capell site id (required with --execute; with it, the preview counts posts that are already on the site as skipped)}
        {--layout-id= : Target layout id for imported pages (required with --execute)}
        {--type-id= : Target page type/blueprint id for imported pages (required with --execute)}
        {--actor-id= : Authorized Capell user id for the import (required with --execute)}
        {--language-id= : Target language id (defaults to the target site language)}
        {--update-fields= : Comma-separated fields (title, content, excerpt) to update on pages from an earlier import; edited fields are left alone}';

    protected $description = 'Read a WordPress WXR export and build a Migration Assistant preview.';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('capell-wordpress-importer::commands.import.description');
    }

    public function handle(): int
    {
        $path = $this->argument('path');

        if (! is_string($path) || $path === '') {
            throw new RuntimeException((string) __('capell-wordpress-importer::commands.import.path_required'));
        }

        if ((bool) $this->option('execute')) {
            try {
                return $this->executeImport($path);
            } catch (AuthorizationException|ImportExecutionAuthorizationException $exception) {
                // A refusal is an answer, not a fault: it needs its reason and no stack trace.
                $this->components->error(OutputFormatter::escape($exception->getMessage()));

                return SymfonyCommand::FAILURE;
            }
        }

        $importPreview = BuildWordPressImportPreviewAction::run($path, $this->optionalIntOption('site-id'));
        $result = $importPreview->readResult;
        $preview = $importPreview->preview;
        $omittedCount = is_numeric($result->metadata['skipped_item_count'] ?? null) ? (int) $result->metadata['skipped_item_count'] : 0;
        $itemErrors = $result->metadata['item_errors'] ?? [];
        $itemErrors = is_array($itemErrors) ? array_values(array_filter($itemErrors, is_string(...))) : [];

        $leftBehind = $this->leftBehind($result->metadata['left_behind'] ?? null);

        if ((bool) $this->option('json')) {
            $this->output->writeln(json_encode([...$preview->toArray(), 'omitted_items' => ['count' => $omittedCount, 'errors' => $itemErrors], 'left_behind' => $leftBehind], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return SymfonyCommand::SUCCESS;
        }

        $this->components->info((string) __('capell-wordpress-importer::commands.import.read_summary', [
            'count' => $result->count(),
            'filename' => is_scalar($result->metadata['filename'] ?? null)
                ? (string) $result->metadata['filename']
                : basename((string) $importPreview->path),
        ]));

        if ($omittedCount > 0) {
            $this->components->warn((string) __('capell-wordpress-importer::commands.import.omitted_summary', ['count' => $omittedCount, 'shown' => count($itemErrors)]));
            foreach ($itemErrors as $itemError) {
                $this->components->warn($itemError);
            }
        }

        foreach ($preview->errors as $error) {
            $this->components->warn($error);
        }

        $this->table(
            [
                (string) __('capell-wordpress-importer::commands.import.columns.rows'),
                (string) __('capell-wordpress-importer::commands.import.columns.creates'),
                (string) __('capell-wordpress-importer::commands.import.columns.skips'),
                (string) __('capell-wordpress-importer::commands.import.columns.target'),
            ],
            [[count($preview->rows), $preview->creates, $preview->skips, $preview->target]],
        );

        $this->showLeftBehind($leftBehind);

        return $preview->errors === [] ? SymfonyCommand::SUCCESS : SymfonyCommand::FAILURE;
    }

    /**
     * @return array{other_types: array<string, int>, menu_links: int, own_fields: array<string, int>, seo_texts: int, comments: int}
     */
    private function leftBehind(mixed $metadata): array
    {
        $metadata = is_array($metadata) ? $metadata : [];
        $counts = static function (mixed $values): array {
            $counts = [];

            foreach (is_array($values) ? $values : [] as $name => $count) {
                if (is_int($count)) {
                    $counts[(string) $name] = $count;
                }
            }

            return $counts;
        };

        return [
            'other_types' => $counts($metadata['other_types'] ?? null),
            'menu_links' => is_int($metadata['menu_links'] ?? null) ? $metadata['menu_links'] : 0,
            'own_fields' => $counts($metadata['own_fields'] ?? null),
            'seo_texts' => is_int($metadata['seo_texts'] ?? null) ? $metadata['seo_texts'] : 0,
            'comments' => is_int($metadata['comments'] ?? null) ? $metadata['comments'] : 0,
        ];
    }

    /**
     * Name what the export holds and this import leaves in WordPress, so nobody finds out after the move.
     *
     * @param  array{other_types: array<string, int>, menu_links: int, own_fields: array<string, int>, seo_texts: int, comments: int}  $leftBehind
     */
    private function showLeftBehind(array $leftBehind): void
    {
        $lines = array_filter([
            $leftBehind['other_types'] === [] ? null : (string) __('capell-wordpress-importer::commands.import.left_behind.other_types', ['list' => $this->namesWithCounts($leftBehind['other_types'])]),
            $leftBehind['menu_links'] === 0 ? null : (string) __('capell-wordpress-importer::commands.import.left_behind.menu_links', ['count' => $leftBehind['menu_links']]),
            $leftBehind['own_fields'] === [] ? null : (string) __('capell-wordpress-importer::commands.import.left_behind.own_fields', ['list' => $this->namesWithCounts($leftBehind['own_fields'])]),
            $leftBehind['seo_texts'] === 0 ? null : (string) __('capell-wordpress-importer::commands.import.left_behind.seo_texts', ['count' => $leftBehind['seo_texts']]),
            $leftBehind['comments'] === 0 ? null : (string) __('capell-wordpress-importer::commands.import.left_behind.comments', ['count' => $leftBehind['comments']]),
        ]);

        if ($lines === []) {
            return;
        }

        $this->components->warn((string) __('capell-wordpress-importer::commands.import.left_behind.heading'));

        foreach ($lines as $line) {
            $this->line('  - ' . OutputFormatter::escape($line));
        }
    }

    /** @param  array<string, int>  $counts */
    private function namesWithCounts(array $counts): string
    {
        $names = [];

        foreach (array_slice($counts, 0, self::NAMES_SHOWN, true) as $name => $count) {
            $names[] = sprintf('%s (%d)', $name, $count);
        }

        $list = implode(', ', $names);
        $more = count($counts) - count($names);

        return $more > 0
            ? (string) __('capell-wordpress-importer::commands.import.left_behind.and_more', ['list' => $list, 'count' => $more])
            : $list;
    }

    private function executeImport(string $path): int
    {
        $actor = $this->requiredActor();
        $target = new ExternalPageImportTargetData(
            siteId: $this->requiredIntOption('site-id'),
            layoutId: $this->requiredIntOption('layout-id'),
            blueprintId: $this->requiredIntOption('type-id'),
            languageId: $this->optionalIntOption('language-id') ?? $this->siteLanguageId(),
        );

        // A picture the old site does not give is named in the result, and the import finishes.
        config()->set('wordpress-importer.media.try_again_now', true);

        $result = ExecuteWordPressWxrImportAction::run(
            $path,
            $target,
            $actor,
            $this->updateFields(),
        );

        $isSuccess = $result->report->errors === [];
        $notes = ImportNotes::from($result->session->result_summary);
        // Only a finished import has put its pages somewhere.
        $destination = $result->session->status === ImportSessionStatus::Completed ? DescribeImportDestinationAction::run($result->session) : null;

        if ((bool) $this->option('json')) {
            $this->output->writeln(json_encode([
                'session' => [
                    'id' => $result->session->getKey(),
                    'status' => $result->session->status->value,
                ],
                'report' => [
                    'pages_created' => $result->report->pagesCreated,
                    'page_urls_created' => $result->report->pageUrlsCreated,
                    'errors' => $result->report->errors,
                    'notes' => $notes,
                ],
                'destination' => $destination?->toArray(),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $isSuccess ? SymfonyCommand::SUCCESS : SymfonyCommand::FAILURE;
        }

        $summary = __('capell-wordpress-importer::commands.import.executed_summary', [
            'pages' => $result->report->pagesCreated,
            'page_urls' => $result->report->pageUrlsCreated,
            'session' => $this->stringableKey($result->session->getKey()),
        ]);
        $this->components->info(is_string($summary) ? $summary : '');

        if ($destination !== null) {
            $this->components->info(OutputFormatter::escape($destination->message));

            if ($destination->url !== null) {
                $this->line('  ' . OutputFormatter::escape(sprintf('%s: %s', $destination->urlLabel ?? '', $destination->url)));
            }
        }

        foreach ($notes as $note) {
            $this->components->warn(OutputFormatter::escape($note));
        }

        foreach ($result->report->errors as $error) {
            $this->components->error($error);
        }

        return $isSuccess ? SymfonyCommand::SUCCESS : SymfonyCommand::FAILURE;
    }

    private function stringableKey(mixed $key): string
    {
        return is_int($key) || is_string($key) ? (string) $key : '';
    }

    /**
     * @return list<string>
     */
    private function updateFields(): array
    {
        $option = $this->option('update-fields');
        if (! is_string($option) || trim($option) === '') {
            return [];
        }

        $fields = array_values(array_unique(array_map(trim(...), explode(',', mb_strtolower($option)))));
        $invalid = array_values(array_diff($fields, WordPressImportedFields::FIELDS));

        throw_if($invalid !== [], RuntimeException::class, (string) __('capell-wordpress-importer::commands.import.update_fields_invalid', [
            'fields' => implode(', ', $invalid),
            'allowed' => implode(', ', WordPressImportedFields::FIELDS),
        ]));

        return $fields;
    }

    private function requiredIntOption(string $option): int
    {
        $value = $this->optionalIntOption($option);

        if ($value === null) {
            throw new RuntimeException((string) __('capell-wordpress-importer::commands.import.option_required', [
                'option' => '--' . $option,
            ]));
        }

        return $value;
    }

    private function optionalIntOption(string $option): ?int
    {
        $value = $this->option($option);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function requiredActor(): Authenticatable
    {
        $actorId = $this->requiredIntOption('actor-id');
        $actor = auth()->getProvider()->retrieveById($actorId);

        if (! $actor instanceof Authenticatable) {
            throw new RuntimeException((string) __('capell-wordpress-importer::commands.import.actor_not_found'));
        }

        return $actor;
    }

    private function siteLanguageId(): int
    {
        $siteId = $this->requiredIntOption('site-id');
        $site = Site::query()->find($siteId);

        if (! $site instanceof Site || ! is_numeric($site->language_id)) {
            throw new RuntimeException((string) __('capell-wordpress-importer::commands.import.target_site_not_found'));
        }

        return (int) $site->language_id;
    }
}
