<?php

namespace App\Http\Controllers\Auth\Concerns;

use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The end of every sign-in, with or without a two-step code. */
trait CompletesLogin
{
    protected function finishLogin(Request $request, User $user): RedirectResponse
    {
        $request->session()->regenerate();

        $user->forceFill(['logged_in_at' => now()])->saveQuietly();
        ActivityRecorder::record($user, ActivityAction::USER_LOGGED_IN);

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
