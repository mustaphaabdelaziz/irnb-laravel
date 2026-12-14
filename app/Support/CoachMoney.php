<?php

namespace App\Support;

use App\Models\User;

/** Coach money: seen with Finance → view, prices changed with Finance → edit, payments and adjustments with Finance → add. */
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

    /** Paying a coach or adding a bonus / deduction: Finance → view and add. */
    public static function canPay(?User $user): bool
    {
        return self::canSee($user) && $user->hasPermission('finance', 'add');
    }
}
