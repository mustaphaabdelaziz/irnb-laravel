<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parents status (owner 2026-12-18): father and mother alive | deceased, the
 * parents married | divorced | separated. Null = not filled in, so the players
 * on file need no data step. Guarded, so a desktop copy that already has a
 * column is left alone.
 */
return new class extends Migration
{
    private const COLUMNS = ['father_status', 'mother_status', 'parents_status'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('players', $column)) {
                Schema::table('players', function (Blueprint $table) use ($column) {
                    $table->string($column, 20)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('players', $column)) {
                Schema::table('players', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
