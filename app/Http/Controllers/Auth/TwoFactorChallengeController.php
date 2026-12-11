<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesLogin;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\NewLoginNotification;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\TwoFactor\AuthenticatorService;
use App\Services\TwoFactor\EmailCodeService;
use App\Services\TwoFactor\PendingLogin;
use App\Services\TwoFactor\RecoveryCodeService;
use App\Services\TwoFactor\TrustedDeviceService;
use App\Services\TwoFactor\TwoFactorGate;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** /two-factor: the second step of a sign-in from a browser that is not trusted yet. */
class TwoFactorChallengeController extends Controller
{
    use CompletesLogin;

    private const MAX_WRONG = 5;

    public function __construct(
        private EmailCodeService $email,
        private AuthenticatorService $app,
        private RecoveryCodeService $recovery,
        private TrustedDeviceService $devices,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $this->pendingUser($request);
        $this->refuseWhenLockedOut($request, $user);

        if (in_array($request->query('use'), ['email', 'app'], true)) {
            $request->session()->put('2fa.use', $request->query('use'));
        }
        $channel = $this->channel($request, $user);

        $props = [
            'channel' => $channel,
            'canUseEmail' => $channel === 'app' && $user->hasRealEmail(),
            'canUseApp' => $channel === 'email' && $user->hasConfirmedApp(),
            'mailFailed' => (bool) $request->session()->get('two_factor_mail_failed', false),
            'resendIn' => 0,
            'maskedEmail' => null,
            'enroll' => null,
        ];

        if ($channel === 'email') {
            if (! $request->session()->get('2fa.email_sent')) {
                if ($this->email->secondsUntilNextSend($user) === 0) {
                    $sent = $this->email->send($user);
                    $request->session()->put('2fa.email_sent', $sent);
                    $props['mailFailed'] = ! $sent;
                } else {
                    // The hourly cap stopped the first mail: do not imply a code is on its way.
                    $props['mailFailed'] = true;
                }
            }
            $props['resendIn'] = $this->email->secondsUntilNextSend($user);
            $props['maskedEmail'] = self::mask((string) $user->email);
        }

        if ($channel === 'enroll') {
            $secret = $request->session()->get('2fa.enroll_secret');
            if (! is_string($secret)) {
                $secret = $this->app->newSecret();
                $request->session()->put('2fa.enroll_secret', $secret);
            }
            $props['enroll'] = ['qr' => $this->app->qrSvg($user, $secret), 'secret' => $secret];
        }

        return Inertia::render('Auth/TwoFactorChallenge', $props);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:30'],
        ]);

        if ($request->filled('recovery_code')) {
            $this->attempt($request, $user, 'recovery_code', fn () => $this->recovery->consume($user, (string) $request->input('recovery_code')));

            return $this->complete($request, $user, usedRecovery: true);
        }

        $code = (string) $request->input('code');
        $this->attempt($request, $user, 'code', fn () => match ($this->channel($request, $user)) {
            'app' => $this->app->verify($user, (string) $user->two_factor_secret, $code),
            'email' => $this->email->verify($user, $code),
            default => false,
        });

        return $this->complete($request, $user);
    }

    public function resend(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        $this->refuseWhenLockedOut($request, $user);

        if ($this->channel($request, $user) === 'email' && $this->email->secondsUntilNextSend($user) === 0) {
            $sent = $this->email->send($user);
            $request->session()->put('2fa.email_sent', true);
            if (! $sent) {
                $request->session()->flash('two_factor_mail_failed', true);
            }
        }

        return redirect()->route('two-factor.challenge');
    }

    /** A user with no email and no app links an authenticator app now. */
    public function enroll(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        $secret = $request->session()->get('2fa.enroll_secret');

        if ($this->channel($request, $user) !== 'enroll' || ! is_string($secret)) {
            return redirect()->route('two-factor.challenge');
        }

        $request->validate(['code' => ['required', 'string', 'max:20']]);

        $this->attempt($request, $user, 'code', fn () => $this->app->verify($user, $secret, (string) $request->input('code')));

        $user->forceFill([
            'two_factor_method' => 'app',
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();
        ActivityRecorder::record($user, ActivityAction::TWO_FACTOR_METHOD_CHANGED, null, ['method' => 'app']);

        return $this->complete($request, $user, newRecoveryCodes: $this->recovery->generate($user));
    }

    /** @param list<string>|null $newRecoveryCodes shown once on the profile page */
    private function complete(Request $request, User $user, bool $usedRecovery = false, ?array $newRecoveryCodes = null): RedirectResponse
    {
        $remember = PendingLogin::remember($request);
        PendingLogin::clear($request);
        RateLimiter::clear($this->limiterKey($user));

        $this->limitRememberDuration();
        Auth::guard('web')->login($user, $remember);

        $this->devices->pruneExpired($user);
        $device = $this->devices->trust($user, $request);
        ActivityRecorder::record($user, ActivityAction::TWO_FACTOR_DEVICE_TRUSTED, null, ['device' => $device->label]);
        if ($usedRecovery) {
            ActivityRecorder::record($user, ActivityAction::TWO_FACTOR_RECOVERY_USED);
        }

        if ($user->hasRealEmail()) {
            try {
                $user->notify((new NewLoginNotification($device->label, $request->ip(), now()->format('Y-m-d H:i')))->locale(app()->getLocale()));
            } catch (Throwable $e) {
                report($e);
            }
        }

        $response = $this->finishLogin($request, $user);

        if ($newRecoveryCodes !== null) {
            $request->session()->flash('two_factor_recovery_codes', $newRecoveryCodes);

            return redirect()->route('profile.edit');
        }

        return $response;
    }

    /** With two-step sign-in on, "remember me" lasts as long as a trusted device. */
    private function limitRememberDuration(): void
    {
        if (TwoFactorGate::enabled()) {
            Auth::guard('web')->setRememberDuration((int) config('auth.two_factor.trust_days', 30) * 24 * 60);
        }
    }

    /** The user waiting for a code; anything else goes back to the login page. */
    private function pendingUser(Request $request): User
    {
        $id = PendingLogin::userId($request);
        $user = $id ? User::query()->find($id) : null;

        if ($user === null) {
            PendingLogin::clear($request);
            throw new HttpResponseException(redirect()->route('login'));
        }

        if (! $user->is_active) {
            PendingLogin::clear($request);
            throw new HttpResponseException(redirect()->route('login')->withErrors(['username' => trans('auth.disabled')]));
        }

        return $user;
    }

    private function channel(Request $request, User $user): string
    {
        $wanted = $request->session()->get('2fa.use');

        if ($wanted === 'email' && $user->hasRealEmail()) {
            return 'email';
        }
        if ($wanted === 'app' && $user->hasConfirmedApp()) {
            return 'app';
        }

        return $user->twoFactorChannel();
    }

    private function limiterKey(User $user): string
    {
        return '2fa-verify:'.$user->id;
    }

    /**
     * Every code attempt is counted before it is checked, under a per-user lock, so parallel
     * requests cannot slip past the limit. The attempt that reaches the limit sends the user back.
     *
     * @param  Closure(): bool  $verify
     */
    private function attempt(Request $request, User $user, string $field, Closure $verify): void
    {
        try {
            $ok = Cache::lock('2fa-verify-lock:'.$user->id, 10)->block(5, function () use ($request, $user, $verify): bool {
                // The verify closures use this same $user: read the latest codes/secret under the lock.
                $user->refresh();
                $attempts = RateLimiter::hit($this->limiterKey($user), PendingLogin::MAX_AGE_SECONDS);

                if ($attempts > self::MAX_WRONG) {
                    $this->sendBackToLogin($request);
                }

                if ($verify()) {
                    return true;
                }

                if ($attempts >= self::MAX_WRONG) {
                    $this->sendBackToLogin($request);
                }

                return false;
            });
        } catch (LockTimeoutException) {
            $ok = false;
        }

        if (! $ok) {
            throw ValidationException::withMessages([$field => trans('auth.two_factor_invalid')]);
        }
    }

    private function refuseWhenLockedOut(Request $request, User $user): void
    {
        if (RateLimiter::tooManyAttempts($this->limiterKey($user), self::MAX_WRONG)) {
            $this->sendBackToLogin($request);
        }
    }

    private function sendBackToLogin(Request $request): never
    {
        PendingLogin::clear($request);

        throw new HttpResponseException(
            redirect()->route('login')->withErrors(['username' => trans('auth.two_factor_too_many')])
        );
    }

    /** k****@gmail.com */
    private static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).str_repeat('*', max(1, mb_strlen($local) - 1)).'@'.$domain;
    }
}
