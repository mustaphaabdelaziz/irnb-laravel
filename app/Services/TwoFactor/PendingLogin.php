<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Http\Request;

/** The sign-in between "password right" and "code right", kept in the session for 10 minutes. */
final class PendingLogin
{
    public const MAX_AGE_SECONDS = 600;

    public static function start(Request $request, User $user, bool $remember): void
    {
        $request->session()->put('2fa', [
            'user_id' => $user->id,
            'remember' => $remember,
            'started_at' => now()->timestamp,
        ]);
    }

    public static function userId(Request $request): ?int
    {
        $pending = $request->session()->get('2fa');

        if (! is_array($pending) || ! isset($pending['user_id'], $pending['started_at'])) {
            return null;
        }
        if ($pending['started_at'] < now()->timestamp - self::MAX_AGE_SECONDS) {
            return null;
        }

        return (int) $pending['user_id'];
    }

    public static function remember(Request $request): bool
    {
        return (bool) $request->session()->get('2fa.remember', false);
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget('2fa');
    }
}
