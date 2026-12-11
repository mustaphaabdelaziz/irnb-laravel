<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesLogin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\TwoFactor\PendingLogin;
use App\Services\TwoFactor\TwoFactorGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    use CompletesLogin;

    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request. A browser that is not trusted
     * yet must confirm with a two-step code before the sign-in counts.
     */
    public function store(LoginRequest $request, TwoFactorGate $gate): RedirectResponse
    {
        if (TwoFactorGate::enabled()) {
            // "Remember me" lasts as long as a trusted device (30 days), not Laravel's default.
            Auth::guard('web')->setRememberDuration((int) config('auth.two_factor.trust_days', 30) * 24 * 60);
        }

        $request->authenticate();

        $user = $request->user();

        if ($gate->needsChallenge($user, $request)) {
            // This browser only: logout() would also cycle the remember token
            // and sign the user out of their other "remember me" browsers.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->regenerate();
            PendingLogin::start($request, $user, $request->boolean('remember'));

            return redirect()->route('two-factor.challenge');
        }

        return $this->finishLogin($request, $user);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        if ($user = $request->user()) {
            ActivityRecorder::record($user, ActivityAction::USER_LOGGED_OUT);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
