<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Run over SSH on a new host (Hostinger) before the first import: says in one
 * screen whether this server can run the app and take a backup zip.
 */
class ServerCheck extends Command
{
    protected $signature = 'asirem:server-check';

    protected $description = 'Check that this server can run the app and import a backup zip (PHP version, extensions, folders, limits, database).';

    private const EXTENSIONS = [
        'pdo_mysql' => 'the MySQL database',
        'pdo_sqlite' => 'reading backup zips and making backups the desktop can open',
        'zip' => 'backup zips',
        'mbstring' => 'Arabic text',
        'gd' => 'photos and PDFs',
        'intl' => 'accent-aware duplicate check before an import',
        'fileinfo' => 'uploads',
        'openssl' => 'sessions and passwords',
        'dom' => 'PDF reports',
        'zlib' => 'PDF reports',
        'tokenizer' => 'the framework',
        'ctype' => 'the framework',
    ];

    private int $problems = 0;

    public function handle(): int
    {
        $this->line('PHP');
        $this->report(PHP_VERSION_ID >= 80300, 'PHP '.PHP_VERSION, 'PHP 8.3 or newer is needed. Change it in hPanel → PHP Configuration (and check `php -v` over SSH: it can differ).');

        $this->newLine();
        $this->line('Extensions');
        foreach (self::EXTENSIONS as $extension => $why) {
            $this->report(extension_loaded($extension), "{$extension} ({$why})", "Turn on {$extension} in hPanel → PHP Configuration → PHP extensions.");
        }

        $this->newLine();
        $this->line('Folders');
        foreach (['storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache'] as $folder) {
            $this->report(is_writable(base_path($folder)), "{$folder} writable", "Make {$folder} writable (File Manager → Permissions 755).");
        }
        $this->report(is_file(public_path('build/manifest.json')), 'public/build (built screens)', 'Upload the public/build folder made by `npm run build` on the PC.');

        $this->newLine();
        $this->line('Limits (for uploading a backup zip in the browser)');
        $upload = $this->bytes((string) ini_get('upload_max_filesize'));
        $post = $this->bytes((string) ini_get('post_max_size'));
        $this->line(sprintf('  upload_max_filesize %s, post_max_size %s, memory_limit %s, max_execution_time %ss',
            ini_get('upload_max_filesize'), ini_get('post_max_size'), ini_get('memory_limit'), ini_get('max_execution_time')));
        if (min($upload, $post) < 128 * 1024 * 1024) {
            $this->warn('  Zips bigger than '.ini_get('upload_max_filesize').' cannot be uploaded in the browser: put them in storage/app/import with File Manager instead.');
        }
        $this->line('  (Over SSH these are the command-line limits; the website\'s own are in hPanel → PHP Configuration → PHP options.)');

        $this->newLine();
        $this->line('Database');
        try {
            $pdo = DB::connection()->getPdo();
            $version = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
            $this->report(true, DB::connection()->getDriverName()." {$version}, database ".DB::connection()->getDatabaseName(), '');
        } catch (Throwable $e) {
            $this->report(false, 'Connect to the database', 'Check DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD in .env: '.$e->getMessage());
        }

        $this->newLine();
        $this->line('Settings');
        $this->report(config('app.key') !== null && config('app.key') !== '', 'APP_KEY set', 'Run `php artisan key:generate`.');
        $this->report(! config('app.debug'), 'APP_DEBUG off', 'Set APP_DEBUG=false in .env: debug pages show private data.');
        $this->report(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL '.config('app.url'), 'Set APP_URL=https://your-domain in .env.');

        $this->newLine();
        if ($this->problems === 0) {
            $this->info('All good: this server can run the app and import a backup.');

            return self::SUCCESS;
        }

        $this->error("{$this->problems} thing(s) to fix above.");

        return self::FAILURE;
    }

    private function report(bool $ok, string $what, string $fix): void
    {
        if ($ok) {
            $this->line("  <info>✓</info> {$what}");

            return;
        }

        $this->problems++;
        $this->line("  <error>✗</error> {$what}");
        $this->line("    → {$fix}");
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return PHP_INT_MAX;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
