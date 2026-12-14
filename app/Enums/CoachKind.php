<?php

namespace App\Enums;

/** Who a coach is: someone from outside, a club player, a board member or an app user. */
enum CoachKind: string
{
    case External = 'external';
    case Player = 'player';
    case BoardMember = 'board_member';
    case User = 'user';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
