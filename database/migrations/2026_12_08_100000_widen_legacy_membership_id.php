<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A registration's old ID holds a whole membership ID (FB-2022-00017) when a
 * merge or a removed mistake hands it over, so it needs membership_id's 24.
 * At 10, MySQL refused every such merge, and a desktop backup holding one
 * could not be imported. Not on SQLite: it ignores string lengths, and
 * ->change() would rebuild branch_player.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('branch_player', fn (Blueprint $table) => $table->string('legacy_membership_id', 24)->nullable()->change());
        }
    }

    public function down(): void
    {
        // Longer IDs may exist by now, so the column keeps its width.
    }
};
