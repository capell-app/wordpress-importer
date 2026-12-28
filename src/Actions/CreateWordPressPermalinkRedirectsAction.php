<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\TableName;
use Capell\WordPressImporter\Bridges\UrlManager\WordPressUrlManagerRedirectBridge;
use Capell\WordPressImporter\Data\WordPressPermalinkRedirectReportData;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static WordPressPermalinkRedirectReportData run(iterable<array-key, mixed> $pages, ?int $createdByUserId = null)
 */
final class CreateWordPressPermalinkRedirectsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  iterable<array-key, mixed>  $pages
     */
    public function handle(iterable $pages, ?int $createdByUserId = null): WordPressPermalinkRedirectReportData
    {
        if (! CapellCore::isPackageAvailable('capell-app/url-manager')) {
            return WordPressPermalinkRedirectReportData::empty();
        }

        if (! Schema::hasTable(TableName::resolve('url_manager_redirect_rules'))) {
            return WordPressPermalinkRedirectReportData::empty();
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $createdRedirectRuleIds = [];
        $redirects = [];

        foreach ($pages as $page) {
            if (! $page instanceof Page) {
                continue;
            }

            $oldPermalink = $this->oldPermalink($page);
            $targetUrl = $this->targetUrl($page);
            if (PublishSentinel::isDraftValue($page->visible_from) && ! $this->wasPublicOnTheOldSite($page)) {
                // Nobody outside could open it on the old site either, so there is nobody to lead here.
                $skipped++;
                $redirects[] = $this->row($page, $oldPermalink, $targetUrl, 'skipped', 'not_published');

                continue;
            }

            if ($oldPermalink === null) {
                $skipped++;
                $redirects[] = $this->row($page, null, $targetUrl, 'skipped', 'missing_old_permalink');

                continue;
            }

            if ($targetUrl === null) {
                $skipped++;
                $redirects[] = $this->row($page, $oldPermalink, null, 'skipped', 'missing_target_url');

                continue;
            }

            if ($this->samePath($oldPermalink, $targetUrl)) {
                $skipped++;
                $redirects[] = $this->row($page, $oldPermalink, $targetUrl, 'skipped', 'same_target_path');

                continue;
            }

            try {
                $redirectRule = $this->upsertRedirect($oldPermalink, $targetUrl, $page, $createdByUserId);
            } catch (ValidationException) {
                $skipped++;
                $redirects[] = $this->row($page, $oldPermalink, $targetUrl, 'skipped', 'redirect_requires_review');

                continue;
            }

            $redirectRuleId = $this->modelKey($redirectRule);
            $wasCreated = (bool) $redirectRule->wasRecentlyCreated;

            if ($wasCreated) {
                $created++;

                if ($redirectRuleId !== null) {
                    $createdRedirectRuleIds[] = $redirectRuleId;
                }
            } else {
                $updated++;
            }

            $redirects[] = $this->row(
                $page,
                $oldPermalink,
                $targetUrl,
                $wasCreated ? 'created' : 'updated',
                null,
                $redirectRuleId,
            );
        }

        return new WordPressPermalinkRedirectReportData(
            created: $created,
            updated: $updated,
            skipped: $skipped,
            createdRedirectRuleIds: array_values(array_unique($createdRedirectRuleIds)),
            redirects: $redirects,
        );
    }

    private function oldPermalink(Page $page): ?string
    {
        $meta = is_array($page->getAttribute('meta')) ? $page->getAttribute('meta') : [];
        $wordpress = is_array($meta['wordpress'] ?? null) ? $meta['wordpress'] : [];
        $oldPermalink = $wordpress['old_permalink'] ?? $wordpress['link'] ?? null;

        if (! is_string($oldPermalink) || trim($oldPermalink) === '') {
            return null;
        }

        // An address such as "/?p=12" has no path of its own: a redirect from it would take the home page away.
        return trim((string) parse_url(trim($oldPermalink), PHP_URL_PATH), '/') === '' ? null : trim($oldPermalink);
    }

    /**
     * A post that visitors could read on the old site keeps its old address, also while its page waits here as a draft
     * for somebody who may publish: the redirect is there on the day the page goes live.
     */
    private function wasPublicOnTheOldSite(Page $page): bool
    {
        $status = is_array($page->meta) ? ($page->meta['status'] ?? null) : null;

        return is_string($status) && strtolower(trim($status)) === 'publish';
    }

    private function targetUrl(Page $page): ?string
    {
        /** @var EloquentCollection<int, PageUrl>|null $loadedPageUrls */
        $loadedPageUrls = $page->relationLoaded('pageUrls') ? $page->getRelation('pageUrls') : null;
        $pageUrl = $loadedPageUrls instanceof EloquentCollection
            ? $loadedPageUrls->first(fn (PageUrl $candidate): bool => (bool) $candidate->getAttribute('status'))
            : null;

        if (! $pageUrl instanceof PageUrl) {
            $pageUrl = $page->pageUrls()
                ->where('status', true)
                ->oldest('id')
                ->first();
        }

        $targetUrl = $pageUrl?->getAttribute('url');

        return is_string($targetUrl) && trim($targetUrl) !== '' ? trim($targetUrl) : null;
    }

    private function samePath(string $oldPermalink, string $targetUrl): bool
    {
        $oldPath = parse_url($oldPermalink, PHP_URL_PATH);

        if (! is_string($oldPath) || trim($oldPath) === '') {
            return false;
        }

        return $this->normalizePath($oldPath) === $this->normalizePath($targetUrl);
    }

    private function normalizePath(string $path): string
    {
        $path = strtolower('/' . trim($path, '/'));

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private function upsertRedirect(string $oldPermalink, string $targetUrl, Page $page, ?int $createdByUserId): Model
    {
        return WordPressUrlManagerRedirectBridge::upsert(
            $oldPermalink,
            $targetUrl,
            is_numeric($page->getAttribute('site_id')) ? (int) $page->getAttribute('site_id') : null,
            $this->languageId($page),
            (string) __('capell-wordpress-importer::commands.import.redirect_note'),
            $createdByUserId,
        );
    }

    private function languageId(Page $page): ?int
    {
        /** @var EloquentCollection<int, PageUrl>|null $loadedPageUrls */
        $loadedPageUrls = $page->relationLoaded('pageUrls') ? $page->getRelation('pageUrls') : null;
        $pageUrl = $loadedPageUrls instanceof EloquentCollection ? $loadedPageUrls->first() : null;

        if ($pageUrl instanceof PageUrl && is_numeric($pageUrl->getAttribute('language_id'))) {
            return (int) $pageUrl->getAttribute('language_id');
        }

        $languageId = $page->pageUrls()
            ->where('status', true)
            ->value('language_id');

        return is_numeric($languageId) ? (int) $languageId : null;
    }

    /**
     * @return array{page_id: int|string|null, old_url: string|null, target_url: string|null, status: string, reason: string|null, redirect_rule_id: int|string|null, site_id: int|null, language_id: int|null}
     */
    private function row(
        Page $page,
        ?string $oldUrl,
        ?string $targetUrl,
        string $status,
        ?string $reason,
        int|string|null $redirectRuleId = null,
    ): array {
        return [
            'page_id' => $this->modelKey($page),
            'old_url' => $oldUrl,
            'target_url' => $targetUrl,
            'status' => $status,
            'reason' => $reason,
            'redirect_rule_id' => $redirectRuleId,
            'site_id' => is_numeric($page->getAttribute('site_id')) ? (int) $page->getAttribute('site_id') : null,
            'language_id' => $this->languageId($page),
        ];
    }

    private function modelKey(Model $model): int|string|null
    {
        $key = $model->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }
}
