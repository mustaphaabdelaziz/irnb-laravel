<?php

namespace App\Http\Controllers\Profile;

use App\Http\Controllers\Controller;
use App\Models\TrustedDevice;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\TwoFactor\AuthenticatorService;
use App\Services\TwoFactor\RecoveryCodeService;
use App\Services\TwoFactor\TrustedDeviceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Profile → Security: the signed-in user's own two-step sign-in settings. */
class TwoFactorController extends Controller
{
    public function __construct(
        private AuthenticatorService $app,
        private RecoveryCodeService $recovery,
        private TrustedDeviceService $devices,
    ) {}

    public function method(Request $request): RedirectResponse
    {
        $data = $request->validate(['method' => ['required', Rule::in(['email', 'app'])]]);
        $user = $request->user();

        if ($data['method'] === 'email' && ! $user->hasRealEmail()) {
            return back()->with('error', 'flash.two_factor_no_email');
        }
        if ($data['method'] === 'app' && ! $user->hasConfirmedApp()) {
            return back()->with('error', 'flash.two_factor_app_first');
        }

        $user->forceFill(['two_factor_method' => $data['method']])->save();
        ActivityRecorder::record($user, ActivityAction::TWO_FACTOR_METHOD_CHANGED, null, ['method' => $data['method']]);

        return back()->with('success', 'flash.two_factor_method_saved');
    }

    /** A new secret waits in the session until the user proves the app shows the right code. */
    public function startApp(Request $request): RedirectResponse
    {
        $request->session()->put('two_factor_setup_secret', $this->app->newSecret());

        return back();
    }

    public function cancelApp(Request $request): RedirectResponse
    {
        $request->session()->forget('two_factor_setup_secret');

        return back();
    }

    public function confirmApp(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $secret = $request->session()->get('two_factor_setup_secret');
        $user = $request->user();

        if (! is_string($secret)) {
            return back();
        }
        if (! $this->app->verify($user, $secret, (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => trans('auth.two_factor_invalid')]);
        }

        $user->forceFill([
            'two_factor_method' => 'app',
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $request->session()->forget('two_factor_setup_secret');
        ActivityRecorder::record($user, ActivityAction::TWO_FACTOR_METHOD_CHANGED, null, ['method' => 'app']);

        if ($this->recovery->remaining($user) === 0) {
            $request->session()->flash('two_factor_recovery_codes', $this->recovery->generate($user));
        }

        return back()->with('success', 'flash.two_factor_app_confirmed');
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);

        return back()->with('two_factor_recovery_codes', $this->recovery->generate($request->user()));
    }

    public function destroyDevice(Request $request, TrustedDevice $device): RedirectResponse
    {
        abort_unless($device->user_id === $request->user()->id, 404);

        $device->delete();
        ActivityRecorder::record($request->user(), ActivityAction::TWO_FACTOR_DEVICE_REVOKED, null, ['device' => $device->label]);

        return back()->with('success', 'flash.two_factor_device_removed');
    }

    public function destroyOtherDevices(Request $request): RedirectResponse
    {
        $user = $request->user();
        $count = $this->devices->revokeOthers($user, $this->devices->current($user, $request));

        if ($count > 0) {
            ActivityRecorder::record($user, ActivityAction::TWO_FACTOR_DEVICE_REVOKED, null, ['count' => $count]);
        }

        return back()->with('success', 'flash.two_factor_devices_removed');
    }
}
