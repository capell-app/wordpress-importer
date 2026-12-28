<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Listeners;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Events\ImportCompleting;
use Capell\WordPressImporter\Actions\ImportWordPressMediaForPagesAction;
use Capell\WordPressImporter\Providers\WordPressImporterServiceProvider;

final class ImportWordPressMediaForCompletingImport
{
    public function handle(ImportCompleting $event): void
    {
        // Kept on the cached check, not Core package admission: media import downloads over the
        // network, and admission would hold the lifecycle lock (blocking disable) for every download.
        if (! CapellCore::isPackageEnabled(WordPressImporterServiceProvider::$packageName)) {
            return;
        }

        $pageIds = [...$this->pageIds($event, 'created_page_ids'), ...$this->pageIds($event, 'updated_page_ids')];

        if ($pageIds === []) {
            return;
        }

        $pages = Page::query()
            ->withoutGlobalScopes()
            ->whereIn((new Page)->getKeyName(), $pageIds)
            ->get();

        ImportWordPressMediaForPagesAction::run($pages, $event->session);
    }

    /**
     * @return list<int|string>
     */
    private function pageIds(ImportCompleting $event, string $key): array
    {
        $summary = is_array($event->session->result_summary) ? $event->session->result_summary : [];
        $pageIds = $summary[$key] ?? [];

        if (! is_array($pageIds)) {
            return [];
        }

        return array_values(array_filter(
            $pageIds,
            static fn (mixed $pageId): bool => is_int($pageId) || (is_string($pageId) && trim($pageId) !== ''),
        ));
    }
}
