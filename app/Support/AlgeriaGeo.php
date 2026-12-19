<?php

namespace App\Support;

use App\Models\CountryState;
use Illuminate\Support\Facades\File;

/**
 * The wilaya list and each wilaya's communes, for every form that asks for a
 * place (player form, institutions). Formerly PlayerController::algeriaGeo().
 */
final class AlgeriaGeo
{
    /**
     * The wilayas from the table the migration owns, plus the commune lists
     * keyed by the SAME id the forms submit.
     *
     * Rows with no `code` are stray/duplicate legacy rows the wilaya-sync
     * migration could not identify (see 2026_09_23_100003_official_wilayas.php)
     * — they are excluded so no form offers an uncoded row.
     *
     * @return array{wilayas: array<int, array{id:int,code:?string,name:string,ar_name:?string,localized_name:string}>, communes: array<int, array<int,string>>}
     */
    public static function lists(): array
    {
        $states = CountryState::query()->whereNotNull('code')->orderBy('code')->get();

        $wilayas = $states->map(fn (CountryState $state) => [
            'id' => $state->id,
            'code' => $state->code,
            'name' => $state->name_fr ?: $state->name,
            'ar_name' => $state->name_ar ?: $state->ar_name,
            'localized_name' => $state->localized_name,
        ])->values()->all();

        // The commune file is keyed by the official wilaya number; the forms work
        // in row ids, so translate the keys once here.
        $data = json_decode(File::get(database_path('seeders/algeria_wilayas.json')), true);
        $communes = [];

        foreach ($states as $state) {
            $list = $data['communes'][(string) $state->external_id] ?? [];
            if ($list !== []) {
                $communes[$state->id] = $list;
            }
        }

        return ['wilayas' => $wilayas, 'communes' => $communes];
    }
}
