<?php

namespace App\Http\Middleware;

use App\Services\TwoFactor\TwoFactorGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Two-step sign-in pages exist only when the switch is on, and never on the desktop app. */
class EnsureTwoFactorEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(TwoFactorGate::enabled(), 404);

        return $next($request);
    }
}
