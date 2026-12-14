<?php

namespace App\Support;

use App\Models\User;

/**
 * Money outside the money modules: seen only with Finance → view.
 *
 * Subscriptions, Transactions, Payment orders, Purchase orders and Finance
 * are money by nature and keep their own rights. Everywhere else (players,
 * equipment, reports, activities, board, activity log, team badges…) every
 * figure and every money status is stripped server-side without this check.
 * See docs/superpowers/specs/2026-12-14-money-gate-design.md.
 */
final class Money
{
    public static function canSee(?User $user): bool
    {
        return $user !== null && $user->hasPermission('finance', 'view');
    }
}
