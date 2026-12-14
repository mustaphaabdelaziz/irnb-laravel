<?php

namespace App\Support;

use App\Models\User;

/** Coach prices are money: seen with Finance → view, changed with Finance → view and edit. */
final class CoachMoney
{
    public static function canSee(?User $user): bool
    {
        return $user !== null && $user->hasPermission('finance', 'view');
    }

    public static function canEdit(?User $user): bool
    {
        return self::canSee($user) && $user->hasPermission('finance', 'edit');
    }
}
