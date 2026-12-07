<?php

namespace App\Services\Transfer;

use App\Services\Backup\BackupService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;
use ZipArchive;

/**
 * Loads a backup zip (desktop or web, they are the same format) into the app's
 * own database, whatever its driver: this is how a club's desktop data reaches
 * the MySQL website.
 *
 * The zip's SQLite file is only ever read from a staged copy, so the desktop's
 * data can never be touched. When the website already holds data, a backup of it
 * is written first, and a failed import puts it back.
 */
class BackupImporter
{
    use TemporaryConnections;

    /** @var callable(string): void */
    private $say;

    public function __construct(
        private BackupService $backups,
        private DatabaseCopier $copier,
    ) {
        $this->say = fn (string $line) => null;
    }

    /** @param callable(string): void $say progress lines for the person watching */
    public function onProgress(callable $say): static
    {
        $this->say = $say;

        return $this;
    }

    /**
     * @param  bool  $replace  allowed to replace data the website already has
     * @return array{counts: array<string, int>, warnings: list<string>, backup: ?string, leftover: ?string}
     */
    public function import(string $zipPath, bool $replace = false): array
    {
        return $this->run($zipPath, $replace, true);
    }

    private function run(string $zipPath, bool $replace, bool $backupFirst): array
    {
        if (! is_file($zipPath)) {
            throw new TransferException("That backup file could not be found: {$zipPath}");
        }

        $staging = storage_path('app/backup-tmp/import-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)));
        $source = null;

        try {
            $manifest = $this->unpack($zipPath, $staging);
            $stagedDb = $staging.DIRECTORY_SEPARATOR.'database.sqlite';

            $this->backups->assertHealthyDatabase($stagedDb);
            $this->checkFiles($staging, $manifest);

            $source = $this->openSqlite($stagedDb);

            $newer = $this->copier->unknownMigrations($source);
            if ($newer !== []) {
                throw new TransferException(
                    'That backup comes from a newer version of the app ('.count($newer).' change(s) this website does not have yet). '
                    .'Update the website first, then import again. Nothing was changed.'
                );
            }

            // An older backup is brought up to this version — on the staged copy only.
            ($this->say)('Checking the backup and bringing it up to this version…');
            $this->copier->migrate($source);

            $target = config('database.default');
            $preImport = null;
            $hasData = $this->copier->hasData($target);

            if ($hasData && ! $replace) {
                throw new TransferException(
                    'This website already has data. Importing replaces ALL of it with the backup. '
                    .'Run again with --fresh to do that (a backup of the current data is made first). Nothing was changed.'
                );
            }

            // Read-only checks first: a backup that cannot fit is refused before anything is written.
            $check = $this->copier->preflight($source, $target);
            if ($check['errors'] !== []) {
                throw new TransferException(
                    "The backup has data this database cannot store. Nothing was changed.\n- ".implode("\n- ", $check['errors'])
                );
            }
            foreach ($check['warnings'] as $warning) {
                ($this->say)("Warning: {$warning}");
            }

            if ($hasData && $backupFirst) {
                ($this->say)('Backing up the data this website has now…');
                $preImport = $this->backups->writeTo(
                    storage_path('app/backups/pre-import-'.now()->format('Ymd-His').'.zip')
                );
                ($this->say)("Saved: {$preImport}");
            }

            ($this->say)('Creating the tables and copying the data…');

            try {
                $this->copier->fresh($target);
                $counts = $this->copier->copy($source, $target);
            } catch (Throwable $e) {
                throw $this->putBack($e, $preImport);
            }

            ($this->say)('Putting the photos and documents in place…');
            $leftover = $this->placeFiles($staging, $manifest);

            Cache::flush();

            return [
                'counts' => $counts,
                'warnings' => $check['warnings'],
                'backup' => $preImport,
                'leftover' => $leftover,
            ];
        } finally {
            if ($source !== null) {
                $this->closeConnection($source);
            }
            File::deleteDirectory($staging);
        }
    }

    /** After a failed copy: the website's previous data goes back in from the backup just made. */
    private function putBack(Throwable $failure, ?string $preImport): Throwable
    {
        $message = $failure->getMessage();

        if ($preImport === null) {
            return new TransferException("{$message}\nNothing was imported.", 0, $failure);
        }

        ($this->say)('The import failed. Putting the previous data back…');

        try {
            $this->run($preImport, true, false);
        } catch (Throwable $restore) {
            report($restore);

            return new TransferException(
                "{$message}\nPutting the previous data back ALSO failed: {$restore->getMessage()}\n"
                ."Your previous data is safe in {$preImport} — import that file to get it back.",
                0,
                $failure,
            );
        }

        return new TransferException("{$message}\nThe website's previous data was put back as it was.", 0, $failure);
    }

    /** Checks the manifest and unpacks the zip; returns the manifest. */
    private function unpack(string $zipPath, string $staging): array
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new TransferException('That file is not a backup zip, or it is damaged.');
        }

        try {
            $raw = $zip->getFromName('manifest.json');

            if ($raw === false || $zip->locateName('database.sqlite') === false) {
                throw new TransferException('That archive is not a backup — it has no manifest or database inside.');
            }

            $manifest = json_decode($raw, true);

            if (! $this->backups->isOurs($manifest)) {
                throw new TransferException('That backup belongs to a different application.');
            }

            File::ensureDirectoryExists($staging);

            if (! is_dir($staging)) {
                throw new TransferException("Could not create the working folder: {$staging}");
            }

            if (! $zip->extractTo($staging)) {
                throw new TransferException('The backup archive could not be unpacked.');
            }
        } finally {
            $zip->close();
        }

        return $manifest;
    }

    /** A backup that counts files it does not carry is incomplete: refuse it before anything changes. */
    private function checkFiles(string $staging, array $manifest): void
    {
        if ((int) ($manifest['media_files'] ?? 0) > 0 && ! is_dir($staging.DIRECTORY_SEPARATOR.'media')) {
            throw new TransferException('That backup is incomplete: its photos are missing. Nothing was changed.');
        }

        foreach ((array) ($manifest['private_roots'] ?? []) as $name => $count) {
            if ((int) $count > 0 && ! is_dir($staging.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.$name)) {
                throw new TransferException("That backup is incomplete: its {$name} files are missing. Nothing was changed.");
            }
        }
    }

    /**
     * Swaps the backup's media and private folders in. Like a restore, a folder the
     * backup has none of comes back empty. Returns old folders that could not be
     * deleted (to remove by hand), or null.
     */
    private function placeFiles(string $staging, array $manifest): ?string
    {
        $folders = [$staging.DIRECTORY_SEPARATOR.'media' => $this->backups->mediaPath()];

        foreach ($this->backups->privateRoots() as $name => $live) {
            $folders[$staging.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.$name] = $live;
        }

        $leftovers = [];

        foreach ($folders as $staged => $live) {
            File::ensureDirectoryExists($staged);

            $old = $live.'.old-'.now()->format('Ymd-His');

            if (is_dir($live) && ! @rename($live, $old)) {
                throw new TransferException(
                    "The data was imported, but the files could not be put in place: {$live} is in use. "
                    .'Close anything using it and import again.'
                );
            }

            File::ensureDirectoryExists(dirname($live));

            if (! @rename($staged, $live)) {
                // Moving across disks: copy instead.
                if (! File::copyDirectory($staged, $live)) {
                    if (is_dir($old)) {
                        @rename($old, $live);
                    }

                    throw new TransferException("The data was imported, but the files could not be copied into {$live}.");
                }
            }

            if (is_dir($old) && ! File::deleteDirectory($old)) {
                $leftovers[] = $old;
            }
        }

        return $leftovers === [] ? null : implode(' ; ', $leftovers);
    }
}
