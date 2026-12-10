<?php

/**
 * Builds the website package for Hostinger shared hosting:
 * asirem-web-<version>.zip, to upload into public_html and extract.
 *
 * Run on the development PC, from the project folder:
 *   php deploy/hostinger/package.php [output-folder]
 *
 * It packages the last COMMIT (never uncommitted work, never .env or a database),
 * installs the production PHP packages, builds the screens (npm run build), and
 * adds the root .htaccess, the .env template and the empty storage folders.
 */
$root = dirname(__DIR__, 2);
$out = $argv[1] ?? dirname($root).DIRECTORY_SEPARATOR.'ASIREM-web';
$composer = getenv('COMPOSER_PHAR') ?: trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where composer.phar 2>NUL' : 'command -v composer'));
$composer = strtok($composer, "\r\n") ?: 'composer';

function step(string $what): void
{
    fwrite(STDOUT, "\n== {$what}\n");
}

function run(string $command, string $cwd): void
{
    fwrite(STDOUT, "> {$command}\n");
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $cwd);
    $code = is_resource($process) ? proc_close($process) : 1;
    if ($code !== 0) {
        fwrite(STDERR, "Failed ({$code}): {$command}\n");
        exit(1);
    }
}

function removeTree(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

chdir($root);
$commit = trim((string) shell_exec('git rev-parse --short=8 HEAD'));
$dirty = trim((string) shell_exec('git status --porcelain --untracked-files=no'));
// The GitHub deploy passes the tag (ASIREM_VERSION); on the PC it comes from .env.
$version = getenv('ASIREM_VERSION') ?: 'unknown';
foreach (getenv('ASIREM_VERSION') ? [] : (@file($root.DIRECTORY_SEPARATOR.'.env', FILE_IGNORE_NEW_LINES) ?: []) as $line) {
    if (str_starts_with($line, 'NATIVEPHP_APP_VERSION=')) {
        $version = trim(substr($line, strlen('NATIVEPHP_APP_VERSION=')), " \"'");
    }
}
if ($dirty !== '') {
    fwrite(STDOUT, "Note: uncommitted changes are NOT in the package (it is built from commit {$commit}).\n");
}

$name = "asirem-web-{$version}-{$commit}";
$work = sys_get_temp_dir().DIRECTORY_SEPARATOR.$name;
removeTree($work);
mkdir($work, 0777, true);

step("Exporting commit {$commit}");
$archive = $work.'.src.zip';
run('git archive --format=zip -o '.escapeshellarg($archive).' HEAD', $root);
$zip = new ZipArchive;
$zip->open($archive) === true && $zip->extractTo($work) && $zip->close() || exit("Could not unpack the export.\n");
unlink($archive);

step('Installing production PHP packages');
run(PHP_BINARY.' '.escapeshellarg($composer).' install --no-dev --optimize-autoloader --no-interaction --no-progress', $work);

step('Building the screens');
run('npm ci --prefer-offline --no-audit --no-fund', $work);
run('npm run build', $work);

step('Removing what a server does not need');
// vendor/nativephp/php-bin: ~350 MB of PHP binaries only the desktop builder uses
// (NativePHP prunes it from desktop builds too).
foreach (['node_modules', 'tests', 'docs/superpowers', 'build-support', 'scripts', 'vendor/nativephp/php-bin'] as $dir) {
    removeTree($work.DIRECTORY_SEPARATOR.$dir);
}

step('Adding the Hostinger files');
copy(__DIR__.DIRECTORY_SEPARATOR.'htaccess', $work.DIRECTORY_SEPARATOR.'.htaccess');
copy(__DIR__.DIRECTORY_SEPARATOR.'env.example', $work.DIRECTORY_SEPARATOR.'.env.hostinger.example');
foreach (['storage/app/public', 'storage/app/private', 'storage/app/import', 'storage/app/backups',
    'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $dir) {
    $path = $work.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $dir);
    is_dir($path) || mkdir($path, 0777, true);
    file_exists($path.DIRECTORY_SEPARATOR.'.gitignore') || file_put_contents($path.DIRECTORY_SEPARATOR.'.gitignore', "*\n!.gitignore\n");
}
// The package must never carry a cached config or a database from the PC.
foreach (glob($work.'/bootstrap/cache/*.php') ?: [] as $cached) {
    unlink($cached);
}

step('Zipping');
is_dir($out) || mkdir($out, 0777, true);
$target = $out.DIRECTORY_SEPARATOR.$name.'.zip';
@unlink($target);
$zip = new ZipArchive;
$zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || exit("Could not write {$target}\n");
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
$count = 0;
foreach ($files as $file) {
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($work) + 1));
    if ($relative === '.env' || str_ends_with($relative, '.sqlite')) {
        continue;
    }
    if ($file->isDir()) {
        $zip->addEmptyDir($relative);
    } else {
        $zip->addFile($file->getPathname(), $relative);
        $count++;
    }
}
$zip->close() || exit("Could not finish {$target}\n");
removeTree($work);

fwrite(STDOUT, sprintf("\nDone: %s (%d files, %.1f MB)\n", $target, $count, filesize($target) / 1048576));
