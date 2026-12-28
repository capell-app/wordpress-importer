<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Listeners;

use Capell\MigrationAssistant\Events\ImportCompleting;
use Capell\MigrationAssistant\Support\ImportTarget;
use Capell\WordPressImporter\Actions\CreateWordPressRedirectsForSessionAction;

final class CreateWordPressRedirectsForCompletingImport
{
    public function handle(ImportCompleting $event): void
    {
        // Pages in a workspace are not on the site yet, and a redirect would lead to "not found". Theirs are made when
        // the workspace is published: CreateWordPressRedirectsForPublishedWorkspace.
        if (ImportTarget::draftOf($event->session) !== null) {
            return;
        }

        CreateWordPressRedirectsForSessionAction::run($event->session);
    }
}
