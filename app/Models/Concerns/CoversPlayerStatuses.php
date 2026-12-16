<?php

namespace App\Models\Concerns;

use App\Models\Player;

/** For a TargetsPlayers model: whether a player status is covered by its ticked statuses. */
trait CoversPlayerStatuses
{
    /**
     * Whether a player with this status may be put on it: no status always,
     * `left` never, otherwise any status when none is ticked, else a ticked one.
     */
    public function coversStatus(mixed $statusId): bool
    {
        if ($statusId === null || $statusId === '') {
            return true;
        }

        // Once per model: the page asks for every assignee.
        if ((int) $statusId === once(fn () => Player::leftStatusId())) {
            return false;
        }

        return $this->statuses->isEmpty() || $this->statuses->contains('id', (int) $statusId);
    }
}
