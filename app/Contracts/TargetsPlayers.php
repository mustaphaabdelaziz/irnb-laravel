<?php

namespace App\Contracts;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Something put on players by category, branch and status (a subscription, a
 * handout). Player::scopeEligibleFor reads these three lists; an empty list
 * means "all" (statuses: all but `left`).
 */
interface TargetsPlayers
{
    public function categories(): BelongsToMany;

    public function branches(): BelongsToMany;

    public function statuses(): BelongsToMany;
}
