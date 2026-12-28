<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Listeners;

use Capell\Core\Events\Capabilities\PublishingWorkspaceTransitioned;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportTarget;
use Capell\WordPressImporter\Actions\CreateWordPressRedirectsForSessionAction;

/** The pages of an import went live with their workspace, so from now on their old addresses lead to them. */
final class CreateWordPressRedirectsForPublishedWorkspace
{
    public function handle(PublishingWorkspaceTransitioned $event): void
    {
        if ($event->transition->transition !== 'published') {
            return;
        }

        // The pages are live by now, so nothing here may turn the publish into an error.
        rescue(static function () use ($event): void {
            // Also of an import that failed part way: its pages went live as well.
            ImportSession::query()
                ->where('source_environment', 'wordpress-wxr')
                ->where('target_id', $event->transition->workspaceId)
                ->get()
                ->filter(static fn (ImportSession $session): bool => ImportTarget::draftOf($session) === $event->transition->workspaceId)
                ->each(static fn (ImportSession $session): mixed => rescue(static fn () => CreateWordPressRedirectsForSessionAction::run($session)));
        });
    }
}
