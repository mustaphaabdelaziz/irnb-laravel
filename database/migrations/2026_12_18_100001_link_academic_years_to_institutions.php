<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The school names typed so far become institutions (owner, 2026-12-18): one
 * per distinct trimmed name, linked to the years that typed it. The typed
 * text stays on the year as a read-only fallback.
 *
 * Idempotent (the desktop build runs migrate on every boot): only years with
 * no institution yet are read, and a name already created without a city is
 * reused, so a second run creates nothing and a half-done run finishes. On
 * MySQL that lookup ignores case (column collation): two spellings differing
 * only in case share one institution there.
 *
 * The type is guessed from the most common education level of the name's
 * years (tie: the level of the oldest year); an unknown level gives no type.
 * Self-contained on purpose: a migration must not depend on app classes.
 */
return new class extends Migration
{
    private const LEVEL_TO_TYPE = [
        'primary' => 'primary',
        'middle' => 'middle',
        'secondary' => 'secondary',
        'vocational' => 'vocational',
        'licence' => 'university',
        'master' => 'university',
        'doctorate' => 'university',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('institutions') || ! Schema::hasColumn('player_academic_years', 'institution_id')) {
            return;
        }

        $groups = [];
        $rows = DB::table('player_academic_years')
            ->whereNull('institution_id')
            ->whereNotNull('institution')
            ->orderBy('id')
            ->get(['id', 'institution', 'education_level']);

        foreach ($rows as $row) {
            $name = self::clean((string) $row->institution);
            if ($name === '') {
                continue;
            }
            $groups[$name]['ids'][] = (int) $row->id;
            $groups[$name]['levels'][] = (string) $row->education_level;
        }

        foreach ($groups as $name => $group) {
            $name = (string) $name; // a numeric name became an int array key

            $id = DB::table('institutions')->where('name', $name)->whereNull('city')->orderBy('id')->value('id');
            if ($id === null) {
                $now = now();
                $id = DB::table('institutions')->insertGetId([
                    'name' => $name,
                    'type' => self::guessType($group['levels']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach (array_chunk($group['ids'], 500) as $chunk) {
                DB::table('player_academic_years')->whereIn('id', $chunk)->update(['institution_id' => $id]);
            }
        }
    }

    /** Links may have been edited since: nothing to undo safely. */
    public function down(): void {}

    /** Trimmed of ASCII and no-break spaces. */
    private static function clean(string $text): string
    {
        return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text);
    }

    /** @param  list<string>  $levels  in year order, oldest first */
    private static function guessType(array $levels): ?string
    {
        $counts = array_count_values($levels); // keys in order of first appearance
        arsort($counts); // stable since PHP 8: a tie keeps the oldest year's level first

        return self::LEVEL_TO_TYPE[array_key_first($counts)] ?? null;
    }
};
