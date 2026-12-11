<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** 6-digit sign-in codes sent by email. Only a hash is kept, in the cache, for 10 minutes. */
final class EmailCodeService
{
    public const TTL_MINUTES = 10;

    private const COOLDOWN_SECONDS = 60;

    private const PER_HOUR = 5;

    public function send(User $user): bool
    {
        RateLimiter::hit($this->cooldownKey($user), self::COOLDOWN_SECONDS);
        RateLimiter::hit($this->hourKey($user), 3600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($this->codeKey($user), Hash::make($code), now()->addMinutes(self::TTL_MINUTES));

        try {
            $user->notify((new TwoFactorCodeNotification($code))->locale(app()->getLocale()));

            return true;
        } catch (Throwable $e) {
            report($e);
            Cache::forget($this->codeKey($user));

            return false;
        }
    }

    public function secondsUntilNextSend(User $user): int
    {
        $wait = 0;

        if (RateLimiter::tooManyAttempts($this->cooldownKey($user), 1)) {
            $wait = RateLimiter::availableIn($this->cooldownKey($user));
        }
        if (RateLimiter::tooManyAttempts($this->hourKey($user), self::PER_HOUR)) {
            $wait = max($wait, RateLimiter::availableIn($this->hourKey($user)));
        }

        return $wait;
    }

    public function verify(User $user, string $code): bool
    {
        $hash = Cache::get($this->codeKey($user));
        $code = preg_replace('/\D/', '', $code);

        if (! is_string($hash) || strlen($code) !== 6 || ! Hash::check($code, $hash)) {
            return false;
        }

        Cache::forget($this->codeKey($user));

        return true;
    }

    private function codeKey(User $user): string
    {
        return '2fa:email:'.$user->id;
    }

    private function cooldownKey(User $user): string
    {
        return '2fa-send-cooldown:'.$user->id;
    }

    private function hourKey(User $user): string
    {
        return '2fa-send:'.$user->id;
    }
}
