<?php

namespace App\Console\Commands;

use App\Services\Transfer\BackupImporter;
use App\Services\Transfer\TransferException;
use Illuminate\Console\Command;

class ImportBackup extends Command
{
    protected $signature = 'asirem:import-backup
        {zip : Path to a backup zip made by the desktop app (Backups → Create backup) or by the website}
        {--fresh : Replace the data this website already has (a backup of it is made first)}
        {--force : With --fresh, skip the confirmation question}';

    protected $description = 'Load a backup zip (database, photos, documents) into this install, whatever its database (MySQL, SQLite). The zip itself is never changed.';

    public function handle(BackupImporter $importer): int
    {
        $zip = (string) $this->argument('zip');

        if ($this->option('fresh') && ! $this->option('force')
            && ! $this->confirm('If this website already has data, ALL of it is replaced by the backup (a backup of it is made first). Continue?')) {
            $this->line('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        $this->info("Importing {$zip}");

        try {
            $result = $importer
                ->onProgress(fn (string $line) => $this->line("  {$line}"))
                ->import($zip, (bool) $this->option('fresh'));
        } catch (TransferException $e) {
            $this->newLine();
            $this->error('Import stopped.');
            $this->line($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->table(
            ['Table', 'Rows'],
            collect($result['counts'])->filter()->map(fn ($rows, $table) => [$table, $rows])->values()->all(),
        );

        $this->info('Imported: '.array_sum($result['counts']).' rows in '.count(array_filter($result['counts'])).' tables, every count checked.');

        if ($result['backup']) {
            $this->line("The website's previous data is saved in {$result['backup']}");
        }

        if ($result['leftover']) {
            $this->warn("Old folders could not be deleted; remove them by hand: {$result['leftover']}");
        }

        if ($result['warnings'] !== []) {
            $this->warn(count($result['warnings']).' warning(s) above: those rows were copied as they are.');
        }

        return self::SUCCESS;
    }
}
