<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\WebsiteConfig;
use App\Services\Player\CategoryPlacement;
use App\Services\TwoFactor\TwoFactorGate;
use App\Support\ClubCurrency;
use App\Support\ClubIdentity;
use App\Support\Impersonation;
use App\Support\Season;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $config = WebsiteConfig::singleton();
        $user = $request->user();
        $permissions = $user ? $user->effectivePermissions() : [];
        $isSuperadmin = $user?->isSuperadmin() ?? false;
        // Anyone who can view the members module counts as an "admin" for legacy
        // UI checks (pending-approval badge, header role label, etc.).
        $isAdmin = $isSuperadmin || ($user && $user->hasPermission('users', 'view'));

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user,
                'isAdmin' => $isAdmin,
                'isSuperadmin' => $isSuperadmin,
                'permissions' => $permissions,
                // Set while an admin is logged in as this user ("log in as").
                'impersonator' => fn () => ($id = Impersonation::impersonatorId())
                    ? User::query()->find($id, ['id', 'name'])?->only(['id', 'name'])
                    : null,
                // Who may "log in as" others: superadmin, or the right to edit users.
                'canImpersonate' => $user !== null && Impersonation::allowedFor($user) && ! Impersonation::active(),
                // Two-step sign-in is on for this website (shows "Reset 2FA" on the users page).
                'twoFactor' => TwoFactorGate::enabled(),
            ],
            'locale' => app()->getLocale(),
            // Which page this is, so the `?` help panel can ask for its articles.
            'routeName' => fn () => $request->route()?->getName(),
            // The Settings currency; useCurrency.js turns it into the label
            // shown after amounts. `symbol` is the custom one, or null.
            'currency' => fn () => ['code' => ClubCurrency::code(), 'symbol' => ClubCurrency::symbol()],
            // Gates desktop-only UI (the Backup page) — there is no folder picker on the web.
            'isDesktop' => (bool) config('nativephp-internal.running'),
            // The release number, shown under the product name (NATIVEPHP_APP_VERSION).
            'appVersion' => config('nativephp.version'),
            'appName' => ClubIdentity::name($config),
            'appShortName' => ClubIdentity::shortName($config),
            'branding' => $config->branding,
            // Lazily evaluated so the count query only runs for admins.
            'pendingApprovals' => $isAdmin
                ? fn () => User::where('is_user', true)->where('approved', false)->count()
                : 0,
            // Players outside their category's age band (spec 2026-12-18): menu badge + Players banner.
            'categoryMovesCount' => $user?->hasPermission('players', 'edit')
                ? fn () => app(CategoryPlacement::class)->mismatchCount(Season::current())
                : 0,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // Breeze's auth flows flash 'status'; without this it was
                // set on every password reset and never reached the toast.
                'status' => fn () => $request->session()->get('status'),
            ],
        ];
    }
}
