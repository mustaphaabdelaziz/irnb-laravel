<?php

namespace App\Http\Controllers;

use App\Http\Requests\Player\UpdateAcademicYearRequest;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use Illuminate\Http\RedirectResponse;

/** School years are created by their first grade; here they are corrected (number included) or removed. */
class PlayerAcademicYearController extends Controller
{
    // {academicYear} is scope-bound to {player} in routes/web.php.
    public function update(UpdateAcademicYearRequest $request, Player $player, PlayerAcademicYear $academicYear): RedirectResponse
    {
        $data = $request->validated();

        // Clearing a linked year's pick must stick: drop the old typed name too,
        // or the label would fall back to it. A never-linked year keeps its text.
        if (array_key_exists('institution_id', $data) && $data['institution_id'] === null && $academicYear->institution_id !== null) {
            $data['institution'] = null;
        }

        $academicYear->update($data);

        return back()->with('success', 'flash.academic_year_updated');
    }

    // Its trimesters go with it (cascadeOnDelete on player_academic_records).
    public function destroy(Player $player, PlayerAcademicYear $academicYear): RedirectResponse
    {
        $academicYear->delete();

        return back()->with('success', 'flash.academic_year_deleted');
    }
}
