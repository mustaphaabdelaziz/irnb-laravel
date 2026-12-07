<?php

namespace App\Services\Transfer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Short-lived SQLite connections to a file, registered and removed at run time. */
trait TemporaryConnections
{
    protected function openSqlite(string $path): string
    {
        $name = 'transfer_'.Str::lower(Str::random(8));

        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        return $name;
    }

    protected function closeConnection(string $name): void
    {
        DB::purge($name);

        $connections = config('database.connections');
        unset($connections[$name]);
        config(['database.connections' => $connections]);
    }
}
