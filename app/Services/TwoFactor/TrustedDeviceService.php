<?php

namespace App\Services\TwoFactor;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/** Browsers that passed two-step sign-in. The cookie holds a random token; the table holds only its sha256. */
final class TrustedDeviceService
{
    /** One cookie per club: SESSION_COOKIE differs between clubs. */
    public function cookieName(): string
    {
        return config('session.cookie').'_device';
    }

    public function trust(User $user, Request $request): TrustedDevice
    {
        $days = (int) config('auth.two_factor.trust_days', 30);
        $token = Str::random(40);

        $device = $user->trustedDevices()->create([
            'token_hash' => hash('sha256', $token),
            'label' => DeviceLabel::from($request->userAgent()),
            'ip' => $request->ip(),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);

        Cookie::queue(cookie(
            $this->cookieName(),
            $token,
            $days * 24 * 60,
            config('session.path', '/'),
            config('session.domain'),
            config('session.secure'),
            true,
            false,
            'lax',
        ));

        return $device;
    }

    public function current(User $user, Request $request): ?TrustedDevice
    {
        $token = $request->cookie($this->cookieName());

        if (! is_string($token) || $token === '') {
            return null;
        }

        return $user->trustedDevices()
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();
    }

    public function touch(TrustedDevice $device): void
    {
        $device->forceFill(['last_used_at' => now()])->save();
    }

    /** Remove every trusted device of $user except $keep (null = remove all). */
    public function revokeOthers(User $user, ?TrustedDevice $keep): int
    {
        return $user->trustedDevices()
            ->when($keep !== null, fn ($q) => $q->whereKeyNot($keep->id))
            ->delete();
    }

    public function pruneExpired(User $user): void
    {
        $user->trustedDevices()->where('expires_at', '<=', now())->delete();
    }
}
