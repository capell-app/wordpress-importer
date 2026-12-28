<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Actions;

use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Actions\AppendImportRollbackModelsAction;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\WordPressImporter\Data\WordPressPermalinkRedirectReportData;
use Capell\WordPressImporter\Providers\WordPressImporterServiceProvider;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Leads the old WordPress addresses of an import to its pages, for the pages that are on the site now.
 *
 * @method static void run(ImportSession $session)
 */
final class CreateWordPressRedirectsForSessionAction
{
    use AsFake;
    use AsObject;

    /**
     * @return list<int|string>
     */
    public static function createdPageIds(ImportSession $session): array
    {
        $summary = is_array($session->result_summary) ? $session->result_summary : [];
        $createdPageIds = $summary['created_page_ids'] ?? [];

        if (! is_array($createdPageIds)) {
            return [];
        }

        return array_values(array_filter(
            $createdPageIds,
            static fn (mixed $pageId): bool => is_int($pageId) || (is_string($pageId) && trim($pageId) !== ''),
        ));
    }

    public function handle(ImportSession $session): void
    {
        $pageIds = self::createdPageIds($session);

        if ($pageIds === []) {
            return;
        }

        // Whoever publishes still has the workspace open. The addresses that count are those of the site itself.
        resolve(MigrationAssistantContextResolver::class)->wrap(function () use ($session, $pageIds): void {
            // URL Manager refuses redirect writes inside a transaction, because its graph lock
            // must not be released before the write commits. Package admission runs its work
            // inside a transaction, so the redirects are written between two admitted phases:
            // one that reads the imported pages and one that records this package's report.
            $admission = RunUnderPackageAdmissionAction::run(
                WordPressImporterServiceProvider::$packageName,
                static fn (): Collection => Page::query()->with('pageUrls')->whereKey($pageIds)->get(),
            );

            if (! $admission->admitted || ! $admission->value instanceof Collection) {
                return;
            }

            $report = CreateWordPressPermalinkRedirectsAction::run($admission->value, $session->user_id);

            RunUnderPackageAdmissionAction::run(
                WordPressImporterServiceProvider::$packageName,
                fn () => $this->storeReport($session, $report),
            );
        });
    }

    private function storeReport(ImportSession $session, WordPressPermalinkRedirectReportData $report): void
    {
        $reportPayload = $report->toArray();
        $summary = is_array($session->result_summary) ? $session->result_summary : [];
        $summary['wordpress_permalink_redirects'] = $reportPayload;

        $session
            ->forceFill(['result_summary' => $summary])
            ->save();

        $rollbackReport = $session
            ->rollbackReports()
            ->latest('id')
            ->first();

        if (! $rollbackReport instanceof ImportRollbackReport) {
            return;
        }

        $models = [];
        foreach ($report->createdModels() as $created) {
            $modelClass = $created['class'];
            if (! is_subclass_of($modelClass, Model::class)) {
                continue;
            }
            $model = $modelClass::query()->find($created['id']);
            if ($model instanceof Model) {
                $models[] = $model;
            }
        }
        $rollbackReport = AppendImportRollbackModelsAction::run($rollbackReport, $models);

        $rollbackSummary = is_array($rollbackReport->summary) ? $rollbackReport->summary : [];
        $rollbackSummary['wordpress_permalink_redirects'] = $reportPayload;

        $rollbackReport
            ->forceFill([
                'summary' => $rollbackSummary,
            ])
            ->save();
    }
}
