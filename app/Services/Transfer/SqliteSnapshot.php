<?php

namespace App\Services\Transfer;

use RuntimeException;
use Throwable;

/**
 * Writes a database (MySQL on the web) out as a SQLite file: the same file a
 * desktop backup carries, so a web backup restores on the desktop and on the web.
 */
class SqliteSnapshot
{
    use TemporaryConnections;

    public function __construct(private DatabaseCopier $copier) {}

    public function write(string $connection, string $target): void
    {
        @unlink($target);

        if (@touch($target) === false) {
            throw new RuntimeException("Could not write the database copy: {$target}");
        }

        $name = $this->openSqlite($target);

        try {
            $this->copier->migrate($name);
            $this->copier->copy($connection, $name);
        } catch (Throwable $e) {
            $this->closeConnection($name);
            @unlink($target);

            throw $e;
        }

        $this->closeConnection($name);
    }
}
