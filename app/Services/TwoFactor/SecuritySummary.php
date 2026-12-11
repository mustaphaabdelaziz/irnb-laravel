<?php

namespace App\Services\TwoFactor;

use App\Models\TrustedDevice;
use Illuminate\Http\Request;

/** What the profile Security section shows. */
final class SecuritySummary
{
    public function __construct(
        private TrustedDeviceService $devices,
        private AuthenticatorService $app,
        private RecoveryCodeService $recovery,
    ) {}

    public function for(Request $request): array
    {
        $user = $request->user();
        $current = $this->devices->current($user, $request);
        $setupSecret = $request->session()->get('two_factor_setup_secret');

        return [
            'channel' => $user->twoFactorChannel(),
            'hasRealEmail' => $user->hasRealEmail(),
            'appConfirmed' => $user->hasConfirmedApp(),
            'recoveryLeft' => $this->recovery->remaining($user),
            'setup' => is_string($setupSecret)
                ? ['qr' => $this->app->qrSvg($user, $setupSecret), 'secret' => $setupSecret]
                : null,
            'devices' => $user->trustedDevices()
                ->where('expires_at', '>', now())
                ->orderByDesc('last_used_at')
                ->get()
                ->map(fn (TrustedDevice $d) => [
                    'id' => $d->id,
                    'label' => $d->label,
                    'ip' => $d->ip,
                    'last_used_at' => $d->last_used_at?->toIso8601String(),
                    'expires_at' => $d->expires_at->toIso8601String(),
                    'current' => $current !== null && $current->is($d),
                ])
                ->all(),
        ];
    }
}
