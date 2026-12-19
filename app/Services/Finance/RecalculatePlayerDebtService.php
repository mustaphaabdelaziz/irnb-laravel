<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerSubscription;
use Illuminate\Support\Facades\Schema;

class RecalculatePlayerDebtService
{
    /** players.change_owed exists: old data migrations call forPlayer() before it is added. */
    private static bool $tracksChange = false;

    /**
     * Recompute one subscription's amount_paid from its linked payments,
     * then refresh the owning player's cached outstanding_debt.
     */
    public function forSubscription(PlayerSubscription $sub): void
    {
        $paid = (float) $sub->payments()->where('archived', false)->sum('amount');
        $sub->forceFill(['amount_paid' => $paid])->saveQuietly();

        if ($sub->player) {
            $this->forPlayer($sub->player);
        }
    }

    /**
     * Recompute a player's cached outstanding_debt = sum of remaining over
     * their non-exempt obligations, and change_owed = their open change.
     */
    public function forPlayer(Player $player): void
    {
        $values = ['outstanding_debt' => $player->calculateTotalDebt()];
        if (self::tracksChange()) {
            $values['change_owed'] = PlayerChangeOwed::openTotalFor($player->id);
        }

        $player->forceFill($values)->saveQuietly();
    }

    /** Memoized only once true: a migration run may add the column mid-process. */
    private static function tracksChange(): bool
    {
        return self::$tracksChange = self::$tracksChange || Schema::hasColumn('players', 'change_owed');
    }
}
