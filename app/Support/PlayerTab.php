<?php

namespace App\Support;

use App\Models\Player;

/**
 * The player page's tabs (spec 2026-12-20 §2): the key a link or a redirect
 * puts in ?tab= so the page opens where the user was working. The overview is
 * the default and is never written in the URL.
 */
final class PlayerTab
{
    public const OVERVIEW = 'overview';

    public const MONEY = 'money';

    public const ATTENDANCE = 'attendance';

    public const DOCUMENTS = 'documents';

    public const STUDIES = 'studies';

    public const EQUIPMENT = 'equipment';

    public const PROFILE = 'profile';

    /** Display order of the tab bar. */
    public const ALL = [self::OVERVIEW, self::MONEY, self::ATTENDANCE, self::DOCUMENTS, self::STUDIES, self::EQUIPMENT, self::PROFILE];

    /** The player page's URL, opened on $tab. */
    public static function url(Player|int $player, string $tab = self::OVERVIEW): string
    {
        $id = $player instanceof Player ? $player->getKey() : $player;

        return $tab === self::OVERVIEW
            ? route('players.show', $id)
            : route('players.show', ['player' => $id, 'tab' => $tab]);
    }
}
