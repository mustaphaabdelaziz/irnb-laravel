<?php

namespace App\Providers;

use App\Services\Backup\BackupBeforeMigrating;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Help\HelpArticleParser;
use App\Services\Help\HelpLibrary;
use App\Services\Player\CategoryHistory;
use App\Support\ArabicFold;
use App\Support\ClubTimezone;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // On desktop the DB lives in Electron's userData, not in database/. On a
        // MySQL website there is no SQLite file: backups copy the database out instead.
        $this->app->singleton(BackupService::class, fn ($app) => new BackupService(
            $app->make(BackupSettings::class),
            config('nativephp-internal.database_path')
                ?: (config('database.connections.'.config('database.default').'.driver') === 'sqlite'
                    ? database_path('database.sqlite')
                    : null),
            storage_path('app/public'),
            [
                // Private (P3): served only through authenticated routes, so they live
                // on the private disk — and must still come back with a restore.
                'player-documents' => storage_path('app/private/player-documents'),
                'minutes' => storage_path('app/private/minutes'),
                'receipts' => storage_path('app/private/receipts'),
                'activities' => storage_path('app/private/activities'),
            ],
        ));

        $this->app->singleton(HelpLibrary::class, fn ($app) => new HelpLibrary(
            $app->make(HelpArticleParser::class),
            resource_path('help'),
            public_path('help-shots'),
        ));

        // Holds the review-apply context between the caller and BranchRegistration's hook.
        $this->app->singleton(CategoryHistory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Run on the club's clock (Settings → timezone), not the server's, so
        // "today" and the season of a payment are the club's local ones. The
        // desktop app boots the same way: its database is wired up by the
        // NativePHP package provider, which boots before this one.
        ClubTimezone::apply();

        Event::listen(CommandStarting::class, BackupBeforeMigrating::class);

        // Arabic-spelling-insensitive text search: «ابراهيم» finds «إبراهيم».
        QueryBuilder::macro('whereFolded', fn (string $column, string $text) => ArabicFold::where($this, $column, $text));
        QueryBuilder::macro('orWhereFolded', fn (string $column, string $text) => ArabicFold::where($this, $column, $text, 'or'));

        // Inside the NativePHP desktop app the server runs on a dynamic
        // localhost port, so public-disk URLs must be relative to resolve
        // against whatever host/port the window is using.
        if (config('nativephp-internal.running')) {
            config(['filesystems.disks.public.url' => '/media']);
        } else {
            // Not on desktop: its `php -S` serves one request at a time, so
            // prefetching every page chunk queued the page's own requests
            // behind them. The chunks load from local disk there anyway.
            Vite::prefetch(concurrency: 3);
        }
    }
}
