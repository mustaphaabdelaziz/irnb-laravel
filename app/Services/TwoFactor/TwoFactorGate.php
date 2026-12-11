<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Http\Request;

final class TwoFactorGate
{
    public function __construct(private TrustedDeviceService $devices) {}

    /** On for this website: the switch is set and this is not the offline desktop app. */
    public static function enabled(): bool
    {
        return (bool) config('auth.two_factor.enabled') && ! config('nativephp-internal.running');
    }

    /** True when this sign-in must be confirmed with a code. A matching trusted device is marked as used. */
    public function needsChallenge(User $user, Request $request): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $device = $this->devices->current($user, $request);
        if ($device === null) {
            return true;
        }

        $this->devices->touch($device);

        return false;
    }
}
