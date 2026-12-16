<?php

namespace App\Http\Controllers;

use App\Http\Requests\Handout\SavePlayerHandoutRequest;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Services\Handouts\SavePlayerHandout;
use Illuminate\Http\RedirectResponse;

/** The player page's handout rows (handouts → edit; see config/permissions.php). */
class PlayerHandoutController extends Controller
{
    public function update(SavePlayerHandoutRequest $request, Player $player, PlayerHandout $playerHandout, SavePlayerHandout $save): RedirectResponse
    {
        $save($playerHandout, $request->validated(), $request->user());

        return back()->with('success', 'flash.handout_row_saved');
    }
}
