<?php

namespace App\Services\Competitions;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who may change a team's squads, matches and call-ups. Role permissions
 * decide WHAT a user may do; this decides FOR WHICH TEAMS. A user whose role
 * is limited to its own teams (`own_teams_only`, the coach role) manages only
 * the teams whose coach file is linked to their login for that season, and still views every team.
 */
final class TeamAccess
{
    public static function isScoped(User $user): bool
    {
        return ! $user->isGodAdmin() && (bool) $user->role?->own_teams_only;
    }

    public static function canManage(User $user, Team $team, int $season): bool
    {
        if (! self::isScoped($user)) {
            return true;
        }

        return self::assignments($user, $season)->where('team_coaches.team_id', $team->id)->exists();
    }

    public static function authorize(User $user, Team $team, int $season): void
    {
        abort_unless(self::canManage($user, $team, $season), 403);
    }

    /** @return list<int>|null the team ids the user manages in $season; null means every team. */
    public static function manageableTeamIds(User $user, int $season): ?array
    {
        if (! self::isScoped($user)) {
            return null;
        }

        return self::assignments($user, $season)->pluck('team_coaches.team_id')->map(fn ($id) => (int) $id)->all();
    }

    /** The user's team rows for the season, through the coach file linked to the login. */
    private static function assignments(User $user, int $season): \Illuminate\Database\Query\Builder
    {
        return DB::table('team_coaches')
            ->join('coaches', 'coaches.id', '=', 'team_coaches.coach_id')
            ->where('coaches.user_id', $user->id)
            ->where('team_coaches.season_start_year', $season);
    }
}
