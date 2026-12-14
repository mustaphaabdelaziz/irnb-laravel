<?php

namespace App\Enums;

/** A coach's answer for one session; null on the line = not answered yet. */
enum CoachPresence: string
{
    case Present = 'present';
    case Absent = 'absent';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
