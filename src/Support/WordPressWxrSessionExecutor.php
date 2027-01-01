<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Support;

use Capell\MigrationAssistant\Contracts\ImportSessionExecutor;
use Capell\MigrationAssistant\Contracts\KeepsImportFiles;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\WordPressImporter\Actions\ExecuteWordPressSpoolSessionAction;
use Capell\WordPressImporter\Actions\ReauthorizeWordPressWxrSessionAction;
use Capell\WordPressImporter\Actions\SpoolWordPressWxrAction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Override;
use RuntimeException;

final class WordPressWxrSessionExecutor implements ImportSessionExecutor, KeepsImportFiles
{
    public function supports(ImportSession $session): bool
    {
        return $session->source_environment === 'wordpress-wxr';
    }

    public function canRetry(ImportSession $session): bool
    {
        $disk = $this->disk($session);
        $manifestPath = $session->source_package_path;

        return $disk instanceof Filesystem
            && is_string($manifestPath)
            && $manifestPath !== ''
            && $disk->exists($manifestPath);
    }

    public function execute(ImportSession $session): void
    {
        $actor = auth()->user();
        ReauthorizeWordPressWxrSessionAction::run($session, $actor instanceof Authenticatable ? $actor : null);

        ExecuteWordPressSpoolSessionAction::run($session);
    }

    #[Override]
    public function sizeOfFiles(ImportSession $session): int
    {
        [$disk, $directory] = $this->files($session);

        return array_sum(array_map($disk->size(...), $disk->allFiles($directory)));
    }

    #[Override]
    public function removeFiles(ImportSession $session): void
    {
        [$disk, $directory] = $this->files($session);

        throw_if($disk->directoryExists($directory) && ! $disk->deleteDirectory($directory), RuntimeException::class, 'The files of a WordPress import could not be removed.');
    }

    /**
     * The folder of this import and no other: directly under the one for WordPress imports, named by the id it was made
     * with, and holding the file the import reads from.
     *
     * @return array{0: Filesystem, 1: string}
     */
    private function files(ImportSession $session): array
    {
        $disk = $this->disk($session);
        $directory = (string) $session->working_dir;
        $ours = $disk instanceof Filesystem
            && dirname($directory) === SpoolWordPressWxrAction::folder()
            && Str::isUuid(basename($directory))
            && $session->source_package_path === $directory . '/manifest.json';

        throw_unless($ours, RuntimeException::class, 'The files of a WordPress import are not where they belong.');

        return [$disk, $directory];
    }

    private function disk(ImportSession $session): ?Filesystem
    {
        $disk = data_get($session->manifest, 'wordpress_wxr.disk', config('migration-assistant.disk', 'local'));

        return is_string($disk) && $disk !== '' ? Storage::disk($disk) : null;
    }
}
