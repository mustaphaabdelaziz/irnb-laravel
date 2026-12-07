<?php

namespace Tests\Feature\Transfer;

use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Transfer\DatabaseCopier;
use App\Services\Transfer\SqliteSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * The whole import on the real schema: a desktop backup zip (database + photos +
 * private files) into another install. Here the target is a SQLite file; the same
 * code was run on MariaDB with a copy of real club data.
 */
class BackupImportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'import-'.bin2hex(random_bytes(4));
        foreach (['storage', 'src-media/players', 'live-media/players', 'live-receipts', 'zips'] as $sub) {
            File::ensureDirectoryExists($this->path($sub));
        }
        $this->app->useStoragePath($this->path('storage'));

        // The install being imported into.
        touch($this->path('target.sqlite'));
        config([
            'database.connections.target' => [
                'driver' => 'sqlite', 'database' => $this->path('target.sqlite'), 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'database.default' => 'target',
        ]);

        $this->app->instance(BackupService::class, new BackupService(
            app(BackupSettings::class),
            $this->path('target.sqlite'),
            $this->path('live-media'),
            ['receipts' => $this->path('live-receipts')],
        ));
    }

    protected function tearDown(): void
    {
        DB::purge('target');
        DB::purge('desktop');
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function path(string $sub): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $sub);
    }

    /** A backup zip made exactly as the desktop makes one. */
    private function desktopBackup(string $username = 'ali', ?callable $tweak = null): string
    {
        $db = $this->path("desktop-{$username}.sqlite");
        touch($db);
        config(['database.connections.desktop' => [
            'driver' => 'sqlite', 'database' => $db, 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);

        app(DatabaseCopier::class)->migrate('desktop');
        DB::connection('desktop')->table('users')->insert([
            'name' => 'Ali', 'username' => $username, 'password' => 'x', 'created_at' => '2026-01-02 03:04:05',
        ]);
        if ($tweak) {
            $tweak(DB::connection('desktop'));
        }
        DB::purge('desktop');

        file_put_contents($this->path('src-media/players/photo.jpg'), 'jpeg-bytes');

        $zip = $this->path("zips/desktop-{$username}.zip");
        (new BackupService(app(BackupSettings::class), $db, $this->path('src-media'), []))->writeTo($zip);

        return $zip;
    }

    #[Test]
    public function it_imports_the_data_and_the_photos_into_an_empty_install(): void
    {
        $zip = $this->desktopBackup();
        file_put_contents($this->path('live-receipts/stale.pdf'), 'old');

        $this->artisan('asirem:import-backup', ['zip' => $zip])
            ->expectsOutputToContain('every count checked')
            ->assertSuccessful();

        $this->assertSame('ali', DB::connection('target')->table('users')->value('username'));
        $this->assertSame('jpeg-bytes', file_get_contents($this->path('live-media/players/photo.jpg')));
        // A folder the backup has nothing for comes back empty, as with a restore.
        $this->assertFileDoesNotExist($this->path('live-receipts/stale.pdf'));
        $this->assertFileExists($zip, 'The backup zip itself is never changed.');
    }

    #[Test]
    public function an_install_with_data_is_only_replaced_with_fresh_and_after_a_backup(): void
    {
        $this->artisan('asirem:import-backup', ['zip' => $this->desktopBackup('first')])->assertSuccessful();
        $second = $this->desktopBackup('second');

        $this->artisan('asirem:import-backup', ['zip' => $second])
            ->expectsOutputToContain('already has data')
            ->assertFailed();
        $this->assertSame('first', DB::connection('target')->table('users')->value('username'));

        $this->artisan('asirem:import-backup', ['zip' => $second, '--fresh' => true])
            ->expectsConfirmation('If this website already has data, ALL of it is replaced by the backup (a backup of it is made first). Continue?', 'yes')
            ->expectsOutputToContain('previous data is saved')
            ->assertSuccessful();

        $this->assertSame(['second'], DB::connection('target')->table('users')->pluck('username')->all());
        $saved = glob($this->path('storage/app/backups/pre-import-*.zip'));
        $this->assertCount(1, $saved);

        // The safety backup holds the data that was replaced.
        $zip = new ZipArchive;
        $zip->open($saved[0]);
        $zip->extractTo($this->path('check'));
        $zip->close();
        $pdo = new \PDO('sqlite:'.$this->path('check/database.sqlite'));
        $this->assertSame('first', $pdo->query('SELECT username FROM users')->fetchColumn());
    }

    #[Test]
    public function a_backup_from_a_newer_app_version_is_refused(): void
    {
        $zip = $this->desktopBackup('ali', fn ($db) => $db->table('migrations')->insert(['migration' => '2099_01_01_000000_future', 'batch' => 9]));

        $this->artisan('asirem:import-backup', ['zip' => $zip])
            ->expectsOutputToContain('newer version of the app')
            ->assertFailed();

        $this->assertFalse(DB::connection('target')->getSchemaBuilder()->hasTable('users'));
    }

    #[Test]
    public function a_zip_from_another_application_is_refused(): void
    {
        $zip = $this->path('zips/foreign.zip');
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE);
        $archive->addFromString('manifest.json', json_encode(['app' => 'Someone Else', 'app_id' => 'com.other']));
        $archive->addFromString('database.sqlite', '');
        $archive->close();

        $this->artisan('asirem:import-backup', ['zip' => $zip])
            ->expectsOutputToContain('different application')
            ->assertFailed();
    }

    #[Test]
    public function the_web_backup_writes_any_database_out_as_the_same_sqlite_file(): void
    {
        $this->artisan('asirem:import-backup', ['zip' => $this->desktopBackup()])->assertSuccessful();

        $file = $this->path('snapshot.sqlite');
        app(SqliteSnapshot::class)->write('target', $file);

        $pdo = new \PDO('sqlite:'.$file);
        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame('ali', $pdo->query('SELECT username FROM users')->fetchColumn());
        $this->assertSame(
            DB::connection('target')->table('migrations')->count(),
            (int) $pdo->query('SELECT count(*) FROM migrations')->fetchColumn(),
        );
    }
}
