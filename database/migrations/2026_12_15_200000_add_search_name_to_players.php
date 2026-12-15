<?php

use App\Models\Player;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One folded line of each player's name parts, so the search finds «إبراهيم»
 * when «ابراهيم» is typed (one alef / taa / yaa form, no harakat). The model
 * keeps it in step on every save; this fills it once for the players on file.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('players', 'search_name')) {
            Schema::table('players', function (Blueprint $table) {
                $table->text('search_name')->nullable();
            });
        }

        DB::table('players')
            ->select(array_merge(['id'], Player::SEARCH_NAME_COLUMNS))
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('players')->where('id', $row->id)
                        ->update(['search_name' => Player::searchNameFor((array) $row)]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('players', 'search_name')) {
            Schema::table('players', function (Blueprint $table) {
                $table->dropColumn('search_name');
            });
        }
    }
};
