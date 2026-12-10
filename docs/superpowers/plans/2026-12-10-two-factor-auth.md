# Two-Factor Authentication (website) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** When a user signs in to the ASIREM website from a browser it has not trusted, they must enter a one-time code (email or authenticator app, or a recovery code) after their password; the browser is then trusted for 30 days.

**Architecture:** Login keeps Breeze's `LoginRequest`; after the password matches, `TwoFactorGate` decides whether to challenge. If it does, the user is logged out of this device only, a "pending login" is kept in the session, and `/two-factor` finishes the login. Small single-purpose services under `app/Services/TwoFactor/` handle trusted devices, email codes, TOTP and recovery codes. Everything is behind `TWO_FACTOR_ENABLED` (off by default) and never runs on the desktop app.

**Tech Stack:** Laravel 13, Inertia + Vue 3 (`<script setup>`, vue-i18n), PHPUnit feature tests, `pragmarx/google2fa`, `bacon/bacon-qr-code` (SVG, no remote service).

**Spec:** `docs/superpowers/specs/2026-12-10-two-factor-auth-design.md`

## Global Constraints

- Switch: `TWO_FACTOR_ENABLED` → `config('auth.two_factor.enabled')`, default `false`. Trust period `config('auth.two_factor.trust_days')` = 30.
- 2FA never applies when `config('nativephp-internal.running')` is true (desktop runs offline).
- No CDN / remote assets / remote QR service: QR is server-rendered inline SVG.
- A "real email" is a filled email that does not end with `@local.invalid`.
- Email code: 6 digits, valid 10 minutes, resend cooldown 60 s, max 5 sends per hour per user.
- Wrong codes: 5 per user per 10 minutes (`2fa-verify:{user_id}`), then back to `/login`.
- Recovery codes: 8, format `XXXXX-XXXXX` (hex, upper case), stored as sha256 hashes, shown once.
- Trusted-device cookie: name `config('session.cookie').'_device'`, 30 days, httpOnly, `secure` from `config('session.secure')`, `samesite=lax`, 40-char random token; DB keeps only `hash('sha256', $token)`.
- Client strings: flat dotted keys in `resources/js/i18n/{ar,fr,en}.json` — add the same keys to all three; insert keys only, never reorder or rewrite other keys; no key may be both a message and a prefix of another key; avoid `@`, `|`, `{`/`}` (except placeholders) in message text. Verify with `npm run i18n:check`.
- Server strings (validation errors, mails): `lang/{ar,fr,en}/auth.php` and `lang/{ar,fr,en}.json`.
- Flash messages are i18n keys (`back()->with('success', 'flash.xxx')`), translated client-side.
- Activity: every new `ActivityAction` code goes in `ALL` and in `AREAS['access']`, and gets an `activity.action.<code>` label in all three i18n files.
- Arabic is the primary UI language; RTL. Mail templates set `dir="rtl"` when the locale is `ar`.
- Git: work only in the worktree `D:\irnb-2fa` on branch `feat/two-factor`. Stage explicit files only (`git add <paths>`), never `git add -A`/`.`.
- Commit messages end with: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- Run single tests with: `php vendor/phpunit/phpunit/phpunit --filter <Name>`. Whole suite: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit` (never two suite runs at once).

---

## File Structure

Create:

| Path | Responsibility |
|---|---|
| `database/migrations/2026_12_10_100000_add_two_factor_columns_to_users_table.php` | 4 nullable columns on `users` |
| `database/migrations/2026_12_10_100100_create_trusted_devices_table.php` | `trusted_devices` table |
| `app/Models/TrustedDevice.php` | Trusted browser row |
| `app/Services/TwoFactor/DeviceLabel.php` | "Chrome · Windows" from a user agent |
| `app/Services/TwoFactor/TrustedDeviceService.php` | Trust / find / touch / revoke / prune devices + cookie |
| `app/Services/TwoFactor/EmailCodeService.php` | Send + verify 6-digit email codes, send limits |
| `app/Services/TwoFactor/AuthenticatorService.php` | TOTP secret, QR SVG, verify with replay guard |
| `app/Services/TwoFactor/RecoveryCodeService.php` | Generate / consume / count recovery codes |
| `app/Services/TwoFactor/TwoFactorGate.php` | Is 2FA on here? Does this login need a challenge? |
| `app/Services/TwoFactor/PendingLogin.php` | Session state between password and code |
| `app/Services/TwoFactor/SecuritySummary.php` | Props for the profile Security section |
| `app/Notifications/TwoFactorCodeNotification.php` | Mail with the code |
| `app/Notifications/NewLoginNotification.php` | Mail "new sign-in" |
| `resources/views/mail/two-factor-code.blade.php` | Code mail body |
| `resources/views/mail/new-login.blade.php` | New-login mail body |
| `app/Http/Controllers/Auth/Concerns/CompletesLogin.php` | Shared end of a login (session, logged_in_at, activity, redirect) |
| `app/Http/Controllers/Auth/TwoFactorChallengeController.php` | `/two-factor` page and its 3 POSTs |
| `app/Http/Controllers/Profile/TwoFactorController.php` | Profile Security actions |
| `app/Http/Middleware/EnsureTwoFactorEnabled.php` | 404 when the switch is off or on desktop |
| `resources/js/Pages/Auth/TwoFactorChallenge.vue` | Challenge / enroll page |
| `resources/js/Pages/Profile/Partials/TwoFactorSection.vue` | Profile Security section |
| `resources/help/{ar,fr,en}/getting-started/two-step-sign-in.md` | Help article |
| `tests/Unit/TwoFactor/DeviceLabelTest.php` | |
| `tests/Feature/TwoFactor/TrustedDeviceServiceTest.php` | |
| `tests/Feature/TwoFactor/CodeServicesTest.php` | email, TOTP, recovery services |
| `tests/Feature/TwoFactor/LoginChallengeTest.php` | login + challenge flow |
| `tests/Feature/TwoFactor/ProfileTwoFactorTest.php` | profile actions |
| `tests/Feature/TwoFactor/AdminTwoFactorResetTest.php` | admin reset |

Modify: `composer.json`/`composer.lock`, `config/auth.php`, `app/Models/User.php`, `app/Services/Activity/ActivityAction.php`, `tests/Unit/ActivityRecorderTest.php`, `config/activity.php`, `config/permissions.php`, `bootstrap/app.php`, `routes/auth.php`, `routes/web.php`, `app/Http/Controllers/Auth/AuthenticatedSessionController.php`, `app/Http/Controllers/Auth/PasswordController.php`, `app/Http/Controllers/ProfileController.php`, `app/Http/Controllers/UserController.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/Pages/Profile/Edit.vue`, `resources/js/Pages/Users/Index.vue`, `resources/js/i18n/{ar,fr,en}.json`, `lang/{ar,fr,en}/auth.php`, `lang/{ar,fr,en}.json`, `resources/help/topics.php`, `docs/deploy-hostinger.md`, `deploy/hostinger/env.example`.

---

### Task 0: Worktree

- [ ] **Step 1: Create the worktree from local main**

```bash
cd /d/irnb-laravel
git worktree add ../irnb-2fa -b feat/two-factor main
cp -r vendor ../irnb-2fa/vendor
cp -r node_modules ../irnb-2fa/node_modules
cp .env ../irnb-2fa/.env
cd ../irnb-2fa && npm run build
```

Expected: build finishes ("✓ built in …"). No junctions/symlinks for `vendor` or `node_modules`.

- [ ] **Step 2: Baseline**

Run: `php vendor/phpunit/phpunit/phpunit --filter AuthenticationTest`
Expected: 4 tests pass.

All later paths are relative to `D:\irnb-2fa`.

---

### Task 1: Packages, switch, schema, User helpers

**Files:**
- Modify: `composer.json`, `composer.lock`, `config/auth.php`, `app/Models/User.php`
- Create: both migrations, `app/Models/TrustedDevice.php`
- Test: `tests/Feature/TwoFactor/TrustedDeviceServiceTest.php` (user helpers part; the service part comes in Task 2)

**Interfaces:**
- Produces: `config('auth.two_factor.enabled'): bool`, `config('auth.two_factor.trust_days'): int`; `User::hasRealEmail(): bool`, `User::hasConfirmedApp(): bool`, `User::twoFactorChannel(): string` (`'app'|'email'|'enroll'`), `User::trustedDevices(): HasMany`; `TrustedDevice` model with `user_id, token_hash, label, ip, last_used_at (datetime), expires_at (datetime)`; user columns `two_factor_method`, `two_factor_secret` (encrypted), `two_factor_recovery_codes` (encrypted:array), `two_factor_confirmed_at` (datetime).

- [ ] **Step 1: Install packages**

```bash
composer require pragmarx/google2fa bacon/bacon-qr-code
```

Expected: both added to `composer.json` `require`; `composer.lock` updated.

- [ ] **Step 2: Write the failing test**

Create `tests/Feature/TwoFactor/TrustedDeviceServiceTest.php`:

```php
<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrustedDeviceServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_placeholder_email_is_not_a_real_email(): void
    {
        $this->assertTrue(User::factory()->make(['email' => 'karim@example.com'])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => 'karim@local.invalid'])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => 'KARIM@LOCAL.INVALID'])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => null])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => '  '])->hasRealEmail());
    }

    #[Test]
    public function the_channel_follows_method_email_and_confirmed_app(): void
    {
        $withEmail = User::factory()->create();
        $this->assertSame('email', $withEmail->twoFactorChannel());

        $noEmail = User::factory()->create(['email' => 'x@local.invalid']);
        $this->assertSame('enroll', $noEmail->twoFactorChannel());

        $noEmail->forceFill(['two_factor_secret' => 'SECRET', 'two_factor_confirmed_at' => now()])->save();
        $this->assertSame('app', $noEmail->fresh()->twoFactorChannel());

        $withEmail->forceFill(['two_factor_secret' => 'SECRET', 'two_factor_confirmed_at' => now(), 'two_factor_method' => 'app'])->save();
        $this->assertSame('app', $withEmail->fresh()->twoFactorChannel());

        $withEmail->forceFill(['two_factor_method' => 'email'])->save();
        $this->assertSame('email', $withEmail->fresh()->twoFactorChannel());
    }

    #[Test]
    public function secrets_are_encrypted_and_hidden(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_secret' => 'SECRET', 'two_factor_recovery_codes' => ['a', 'b']])->save();

        $raw = \DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertNotSame('SECRET', $raw);
        $this->assertSame('SECRET', $user->fresh()->two_factor_secret);
        $this->assertSame(['a', 'b'], $user->fresh()->two_factor_recovery_codes);
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->fresh()->toArray());
    }
}
```

- [ ] **Step 3: Run it to verify it fails**

Run: `php vendor/phpunit/phpunit/phpunit --filter TrustedDeviceServiceTest`
Expected: FAIL — `Call to undefined method App\Models\User::hasRealEmail()`.

- [ ] **Step 4: Config switch**

In `config/auth.php`, add before the closing `];`:

```php
    /*
    | Two-step sign-in on the website (never on the desktop app). Off until the
    | owner has checked that the server can send email.
    */
    'two_factor' => [
        'enabled' => (bool) env('TWO_FACTOR_ENABLED', false),
        'trust_days' => 30,
    ],
```

- [ ] **Step 5: Migrations**

`database/migrations/2026_12_10_100000_add_two_factor_columns_to_users_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('two_factor_method', 10)->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['two_factor_method', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
        });
    }
};
```

`database/migrations/2026_12_10_100100_create_trusted_devices_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('label', 120);
            $table->string('ip', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_devices');
    }
};
```

- [ ] **Step 6: TrustedDevice model**

`app/Models/TrustedDevice.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A browser that passed two-step sign-in and is not asked again until expires_at. */
class TrustedDevice extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'label', 'ip', 'last_used_at', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

- [ ] **Step 7: User model**

In `app/Models/User.php`:

1. Extend `$hidden`:

```php
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];
```

2. In the array returned by `casts()`, add:

```php
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
```

3. Add these methods to the class (near the other relations; `HasMany` is already imported):

```php
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    /** A filled email that is not the `@local.invalid` placeholder given to accounts without one. */
    public function hasRealEmail(): bool
    {
        $email = mb_strtolower(trim((string) $this->email));

        return $email !== '' && ! str_ends_with($email, '@local.invalid');
    }

    public function hasConfirmedApp(): bool
    {
        return filled($this->two_factor_secret) && $this->two_factor_confirmed_at !== null;
    }

    /**
     * How this user proves a new device: 'app' (authenticator), 'email' (code by
     * mail) or 'enroll' (no email and no app yet: must link an app first).
     */
    public function twoFactorChannel(): string
    {
        if ($this->two_factor_method === 'app' && $this->hasConfirmedApp()) {
            return 'app';
        }

        if ($this->hasRealEmail()) {
            return 'email';
        }

        return $this->hasConfirmedApp() ? 'app' : 'enroll';
    }
```

- [ ] **Step 8: Run tests**

Run: `php vendor/phpunit/phpunit/phpunit --filter TrustedDeviceServiceTest`
Expected: 3 tests PASS.

- [ ] **Step 9: Commit**

```bash
git add composer.json composer.lock config/auth.php app/Models/User.php app/Models/TrustedDevice.php database/migrations/2026_12_10_100000_add_two_factor_columns_to_users_table.php database/migrations/2026_12_10_100100_create_trusted_devices_table.php tests/Feature/TwoFactor/TrustedDeviceServiceTest.php
git commit -m "feat(2fa): switch, schema and user helpers

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Trusted devices

**Files:**
- Create: `app/Services/TwoFactor/DeviceLabel.php`, `app/Services/TwoFactor/TrustedDeviceService.php`
- Test: `tests/Unit/TwoFactor/DeviceLabelTest.php`, `tests/Feature/TwoFactor/TrustedDeviceServiceTest.php` (append)

**Interfaces:**
- Consumes: `User::trustedDevices()`, `TrustedDevice`, `config('auth.two_factor.trust_days')`.
- Produces:
  - `DeviceLabel::from(?string $userAgent): string`
  - `TrustedDeviceService::cookieName(): string`
  - `TrustedDeviceService::trust(User $user, Request $request): TrustedDevice` (queues the cookie)
  - `TrustedDeviceService::current(User $user, Request $request): ?TrustedDevice` (live row matching the cookie)
  - `TrustedDeviceService::touch(TrustedDevice $device): void`
  - `TrustedDeviceService::revokeOthers(User $user, ?TrustedDevice $keep): int` (`$keep = null` revokes all)
  - `TrustedDeviceService::pruneExpired(User $user): void`

- [ ] **Step 1: Write the failing tests**

`tests/Unit/TwoFactor/DeviceLabelTest.php`:

```php
<?php

namespace Tests\Unit\TwoFactor;

use App\Services\TwoFactor\DeviceLabel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DeviceLabelTest extends TestCase
{
    #[Test]
    public function it_names_common_browsers_and_systems(): void
    {
        $this->assertSame('Chrome · Windows', DeviceLabel::from('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'));
        $this->assertSame('Edge · Windows', DeviceLabel::from('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0'));
        $this->assertSame('Chrome · Android', DeviceLabel::from('Mozilla/5.0 (Linux; Android 14; SM-A546B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36'));
        $this->assertSame('Safari · iOS', DeviceLabel::from('Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Firefox · Linux', DeviceLabel::from('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
        $this->assertSame('? · ?', DeviceLabel::from(null));
    }
}
```

Append to `tests/Feature/TwoFactor/TrustedDeviceServiceTest.php` (add `use App\Services\TwoFactor\TrustedDeviceService;` and `use Illuminate\Http\Request;` at the top):

```php
    private function requestWithCookie(?string $token): Request
    {
        $request = Request::create('/login', 'POST', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36', 'REMOTE_ADDR' => '10.0.0.7']);
        if ($token !== null) {
            $request->cookies->set(app(TrustedDeviceService::class)->cookieName(), $token);
        }

        return $request;
    }

    #[Test]
    public function trust_stores_only_a_hash_and_queues_a_30_day_cookie(): void
    {
        $user = User::factory()->create();
        $service = app(TrustedDeviceService::class);

        $device = $service->trust($user, $this->requestWithCookie(null));

        $cookie = collect(\Cookie::getQueuedCookies())->first(fn ($c) => $c->getName() === $service->cookieName());
        $this->assertNotNull($cookie);
        $this->assertSame(40, strlen($cookie->getValue()));
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame(hash('sha256', $cookie->getValue()), $device->token_hash);
        $this->assertSame('Chrome · Windows', $device->label);
        $this->assertSame('10.0.0.7', $device->ip);
        $this->assertTrue($device->expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));
    }

    #[Test]
    public function current_matches_only_a_live_row_of_the_same_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $service = app(TrustedDeviceService::class);
        $device = $user->trustedDevices()->create([
            'token_hash' => hash('sha256', 'tok'), 'label' => 'x', 'expires_at' => now()->addDay(),
        ]);

        $this->assertTrue($service->current($user, $this->requestWithCookie('tok'))->is($device));
        $this->assertNull($service->current($other, $this->requestWithCookie('tok')));
        $this->assertNull($service->current($user, $this->requestWithCookie('nope')));
        $this->assertNull($service->current($user, $this->requestWithCookie(null)));

        $device->update(['expires_at' => now()->subSecond()]);
        $this->assertNull($service->current($user, $this->requestWithCookie('tok')));
    }

    #[Test]
    public function revoke_others_keeps_one_or_none_and_prune_drops_expired(): void
    {
        $user = User::factory()->create();
        $service = app(TrustedDeviceService::class);
        $make = fn (string $t, $exp) => $user->trustedDevices()->create(['token_hash' => hash('sha256', $t), 'label' => $t, 'expires_at' => $exp]);
        $keep = $make('a', now()->addDay());
        $make('b', now()->addDay());
        $make('c', now()->subDay());

        $service->pruneExpired($user);
        $this->assertSame(['a', 'b'], $user->trustedDevices()->orderBy('label')->pluck('label')->all());

        $service->revokeOthers($user, $keep);
        $this->assertSame(['a'], $user->trustedDevices()->pluck('label')->all());

        $service->revokeOthers($user, null);
        $this->assertSame(0, $user->trustedDevices()->count());
    }
```

- [ ] **Step 2: Run to verify failure**

Run: `php vendor/phpunit/phpunit/phpunit --filter "DeviceLabelTest|TrustedDeviceServiceTest"`
Expected: FAIL — class `App\Services\TwoFactor\DeviceLabel` / `TrustedDeviceService` not found.

- [ ] **Step 3: Implement DeviceLabel**

`app/Services/TwoFactor/DeviceLabel.php`:

```php
<?php

namespace App\Services\TwoFactor;

/** A short "Browser · System" name for a trusted-devices list. Order matters: Edge and Opera also say Chrome, iOS also says Mac OS X, Android also says Linux. */
final class DeviceLabel
{
    public static function from(?string $userAgent): string
    {
        $ua = (string) $userAgent;

        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => '?',
        };

        $system = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh') || str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => '?',
        };

        return mb_substr($browser.' · '.$system, 0, 120);
    }
}
```

- [ ] **Step 4: Implement TrustedDeviceService**

`app/Services/TwoFactor/TrustedDeviceService.php`:

```php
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
```

- [ ] **Step 5: Run tests**

Run: `php vendor/phpunit/phpunit/phpunit --filter "DeviceLabelTest|TrustedDeviceServiceTest"`
Expected: all PASS (7 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Services/TwoFactor/DeviceLabel.php app/Services/TwoFactor/TrustedDeviceService.php tests/Unit/TwoFactor/DeviceLabelTest.php tests/Feature/TwoFactor/TrustedDeviceServiceTest.php
git commit -m "feat(2fa): trusted devices with hashed cookie token

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Code services and mails

**Files:**
- Create: `app/Services/TwoFactor/EmailCodeService.php`, `app/Services/TwoFactor/AuthenticatorService.php`, `app/Services/TwoFactor/RecoveryCodeService.php`, `app/Notifications/TwoFactorCodeNotification.php`, `app/Notifications/NewLoginNotification.php`, `resources/views/mail/two-factor-code.blade.php`, `resources/views/mail/new-login.blade.php`
- Modify: `lang/ar.json`, `lang/fr.json`, `lang/en.json`
- Test: `tests/Feature/TwoFactor/CodeServicesTest.php`

**Interfaces:**
- Produces:
  - `EmailCodeService::TTL_MINUTES = 10`
  - `EmailCodeService::send(User $user): bool` (false = mail failed; counts toward limits)
  - `EmailCodeService::secondsUntilNextSend(User $user): int` (0 = may send)
  - `EmailCodeService::verify(User $user, string $code): bool` (a right code is used up)
  - `AuthenticatorService::newSecret(): string`
  - `AuthenticatorService::qrSvg(User $user, string $secret): string`
  - `AuthenticatorService::verify(User $user, string $secret, string $code): bool` (±1 step, replay refused)
  - `RecoveryCodeService::generate(User $user): array` (list of 8 plain codes; saves hashes)
  - `RecoveryCodeService::consume(User $user, string $code): bool`
  - `RecoveryCodeService::remaining(User $user): int`
  - `TwoFactorCodeNotification::__construct(public readonly string $code)`
  - `NewLoginNotification::__construct(public readonly string $device, public readonly ?string $ip, public readonly string $when)`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TwoFactor/CodeServicesTest.php`:

```php
<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use App\Services\TwoFactor\AuthenticatorService;
use App\Services\TwoFactor\EmailCodeService;
use App\Services\TwoFactor\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class CodeServicesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_email_code_is_sent_verified_once_and_expires(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $service = app(EmailCodeService::class);

        $this->assertTrue($service->send($user));

        $code = null;
        Notification::assertSentTo($user, TwoFactorCodeNotification::class, function ($n) use (&$code) {
            $code = $n->code;

            return true;
        });
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $this->assertFalse($service->verify($user, '000000' === $code ? '111111' : '000000'));
        $this->assertTrue($service->verify($user, $code));
        $this->assertFalse($service->verify($user, $code), 'a code works once');

        $service->send($user);
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 2);
        $this->travel(11)->minutes();
        $second = Notification::sent($user, TwoFactorCodeNotification::class)->last()->code;
        $this->assertFalse($service->verify($user, $second), 'expired after 10 minutes');
    }

    #[Test]
    public function sending_waits_60_seconds_and_stops_after_5_an_hour(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $service = app(EmailCodeService::class);

        $this->assertSame(0, $service->secondsUntilNextSend($user));
        $service->send($user);
        $this->assertGreaterThan(0, $service->secondsUntilNextSend($user));

        for ($i = 0; $i < 4; $i++) {
            $this->travel(61)->seconds();
            $this->assertSame(0, $service->secondsUntilNextSend($user));
            $service->send($user);
        }

        $this->travel(61)->seconds();
        $this->assertGreaterThan(60, $service->secondsUntilNextSend($user), 'hourly cap reached');
    }

    #[Test]
    public function a_mail_failure_returns_false_and_leaves_no_code(): void
    {
        $user = User::factory()->create();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp down'));
        $service = app(EmailCodeService::class);

        $this->assertFalse($service->send($user));
        $this->assertFalse($service->verify($user, '123456'));
    }

    #[Test]
    public function an_app_code_works_within_one_step_and_never_twice(): void
    {
        $user = User::factory()->create();
        $service = app(AuthenticatorService::class);
        $g = new Google2FA;
        $secret = $service->newSecret();

        $this->assertFalse($service->verify($user, $secret, '12345'));
        $this->assertTrue($service->verify($user, $secret, $g->getCurrentOtp($secret)));
        $this->assertFalse($service->verify($user, $secret, $g->getCurrentOtp($secret)), 'replay refused');

        $other = User::factory()->create();
        $previous = $g->oathTotp($secret, $g->getTimestamp() - 1);
        $this->assertTrue($service->verify($other, $secret, $previous), 'one step back accepted');
        $tooOld = $g->oathTotp($secret, $g->getTimestamp() - 3);
        $this->assertFalse($service->verify(User::factory()->create(), $secret, $tooOld));
    }

    #[Test]
    public function the_qr_is_an_inline_svg(): void
    {
        $user = User::factory()->create(['username' => 'karim']);
        $svg = app(AuthenticatorService::class)->qrSvg($user, app(AuthenticatorService::class)->newSecret());

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
    }

    #[Test]
    public function recovery_codes_are_hashed_and_work_once(): void
    {
        $user = User::factory()->create();
        $service = app(RecoveryCodeService::class);

        $codes = $service->generate($user);
        $this->assertCount(8, $codes);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{5}-[0-9A-F]{5}$/', $codes[0]);
        $this->assertNotContains($codes[0], $user->fresh()->two_factor_recovery_codes);
        $this->assertSame(8, $service->remaining($user->fresh()));

        $typed = strtolower(str_replace('-', '', $codes[0]));
        $this->assertTrue($service->consume($user->fresh(), $typed), 'case and dash do not matter');
        $this->assertFalse($service->consume($user->fresh(), $codes[0]), 'used once');
        $this->assertSame(7, $service->remaining($user->fresh()));
        $this->assertFalse($service->consume($user->fresh(), 'FFFFF-FFFFF'));
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `php vendor/phpunit/phpunit/phpunit --filter CodeServicesTest`
Expected: FAIL — `Class "App\Services\TwoFactor\EmailCodeService" not found`.

- [ ] **Step 3: EmailCodeService**

`app/Services/TwoFactor/EmailCodeService.php`:

```php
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
```

- [ ] **Step 4: AuthenticatorService**

`app/Services/TwoFactor/AuthenticatorService.php`:

```php
<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;

/** Authenticator-app (TOTP) codes. The QR is drawn here as SVG: no remote service. */
final class AuthenticatorService
{
    private Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA;
    }

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function qrSvg(User $user, string $secret): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'asirem';
        $url = $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->username.' - '.$host, $secret);

        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($url);

        return trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }

    /** Accepts the current step and one either side; a step already used by this user is refused. */
    public function verify(User $user, string $secret, string $code): bool
    {
        $code = (string) preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6 || $secret === '') {
            return false;
        }

        $key = '2fa:totp-last:'.$user->id;
        $timestamp = $this->google2fa->verifyKeyNewer($secret, $code, Cache::get($key), 1);

        if ($timestamp === false) {
            return false;
        }

        Cache::put($key, $timestamp === true ? $this->google2fa->getTimestamp() : $timestamp, now()->addMinutes(5));

        return true;
    }
}
```

- [ ] **Step 5: RecoveryCodeService**

`app/Services/TwoFactor/RecoveryCodeService.php`:

```php
<?php

namespace App\Services\TwoFactor;

use App\Models\User;

/** 8 one-time codes for a lost phone. 40 random bits each, so a sha256 hash is enough. */
final class RecoveryCodeService
{
    /** @return list<string> the plain codes, to show once */
    public function generate(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $hex = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($hex, 0, 5).'-'.substr($hex, 5);
        }

        $user->forceFill([
            'two_factor_recovery_codes' => array_map(fn (string $c) => hash('sha256', $c), $codes),
        ])->save();

        return $codes;
    }

    public function consume(User $user, string $code): bool
    {
        $clean = strtoupper((string) preg_replace('/[^0-9a-fA-F]/', '', $code));
        if (strlen($clean) !== 10) {
            return false;
        }
        $needle = hash('sha256', substr($clean, 0, 5).'-'.substr($clean, 5));

        $hashes = $user->two_factor_recovery_codes ?? [];
        foreach ($hashes as $i => $hash) {
            if (hash_equals((string) $hash, $needle)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public function remaining(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }
}
```

- [ ] **Step 6: Notifications and mail views**

`app/Notifications/TwoFactorCodeNotification.php`:

```php
<?php

namespace App\Notifications;

use App\Services\TwoFactor\EmailCodeService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TwoFactorCodeNotification extends Notification
{
    public function __construct(public readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('two_factor.mail.code_subject', ['app' => config('app.name')]))
            ->view('mail.two-factor-code', [
                'code' => $this->code,
                'minutes' => EmailCodeService::TTL_MINUTES,
                'name' => $notifiable->name,
            ]);
    }
}
```

`app/Notifications/NewLoginNotification.php`:

```php
<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewLoginNotification extends Notification
{
    public function __construct(
        public readonly string $device,
        public readonly ?string $ip,
        public readonly string $when,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('two_factor.mail.login_subject', ['app' => config('app.name')]))
            ->view('mail.new-login', [
                'name' => $notifiable->name,
                'device' => $this->device,
                'ip' => $this->ip ?? '-',
                'when' => $this->when,
            ]);
    }
}
```

`resources/views/mail/two-factor-code.blade.php`:

```blade
@php($rtl = app()->getLocale() === 'ar')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f8fafc;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;text-align:{{ $rtl ? 'right' : 'left' }};">
        <p>{{ __('two_factor.mail.hello', ['name' => $name]) }}</p>
        <p>{{ __('two_factor.mail.code_intro') }}</p>
        <p dir="ltr" style="margin:24px 0;text-align:center;font-size:32px;font-weight:bold;letter-spacing:8px;">{{ $code }}</p>
        <p>{{ __('two_factor.mail.code_expires', ['minutes' => $minutes]) }}</p>
        <p style="color:#64748b;font-size:13px;">{{ __('two_factor.mail.code_ignore') }}</p>
    </div>
</body>
</html>
```

`resources/views/mail/new-login.blade.php`:

```blade
@php($rtl = app()->getLocale() === 'ar')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f8fafc;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;text-align:{{ $rtl ? 'right' : 'left' }};">
        <p>{{ __('two_factor.mail.hello', ['name' => $name]) }}</p>
        <p>{{ __('two_factor.mail.login_intro') }}</p>
        <ul>
            <li>{{ __('two_factor.mail.login_device') }}: <span dir="ltr">{{ $device }}</span></li>
            <li>{{ __('two_factor.mail.login_ip') }}: <span dir="ltr">{{ $ip }}</span></li>
            <li>{{ __('two_factor.mail.login_time') }}: <span dir="ltr">{{ $when }}</span></li>
        </ul>
        <p style="color:#b91c1c;">{{ __('two_factor.mail.login_not_you') }}</p>
    </div>
</body>
</html>
```

- [ ] **Step 7: Server mail strings**

Add these keys to the JSON object in each file (keep existing keys untouched).

`lang/en.json`:

```json
    "two_factor.mail.code_subject": ":app sign-in code",
    "two_factor.mail.hello": "Hello :name,",
    "two_factor.mail.code_intro": "Use this code to finish signing in:",
    "two_factor.mail.code_expires": "The code works for :minutes minutes, one time only.",
    "two_factor.mail.code_ignore": "If you did not try to sign in, ignore this email and change your password.",
    "two_factor.mail.login_subject": "New sign-in to your :app account",
    "two_factor.mail.login_intro": "Your account was just opened on a new device.",
    "two_factor.mail.login_device": "Device",
    "two_factor.mail.login_ip": "IP address",
    "two_factor.mail.login_time": "Time",
    "two_factor.mail.login_not_you": "If this was not you, change your password now and tell the club administrator."
```

`lang/fr.json`:

```json
    "two_factor.mail.code_subject": "Code de connexion :app",
    "two_factor.mail.hello": "Bonjour :name,",
    "two_factor.mail.code_intro": "Utilisez ce code pour terminer la connexion :",
    "two_factor.mail.code_expires": "Le code est valable :minutes minutes, une seule fois.",
    "two_factor.mail.code_ignore": "Si vous n'avez pas essayé de vous connecter, ignorez cet e-mail et changez votre mot de passe.",
    "two_factor.mail.login_subject": "Nouvelle connexion à votre compte :app",
    "two_factor.mail.login_intro": "Votre compte vient d'être ouvert sur un nouvel appareil.",
    "two_factor.mail.login_device": "Appareil",
    "two_factor.mail.login_ip": "Adresse IP",
    "two_factor.mail.login_time": "Heure",
    "two_factor.mail.login_not_you": "Si ce n'était pas vous, changez votre mot de passe maintenant et prévenez le responsable du club."
```

`lang/ar.json`:

```json
    "two_factor.mail.code_subject": "رمز الدخول إلى :app",
    "two_factor.mail.hello": "مرحباً :name،",
    "two_factor.mail.code_intro": "استعمل هذا الرمز لإكمال الدخول:",
    "two_factor.mail.code_expires": "الرمز صالح :minutes دقائق، ولمرة واحدة فقط.",
    "two_factor.mail.code_ignore": "إذا لم تحاول الدخول، تجاهل هذه الرسالة وغيّر كلمة المرور.",
    "two_factor.mail.login_subject": "دخول جديد إلى حسابك في :app",
    "two_factor.mail.login_intro": "فُتح حسابك الآن من جهاز جديد.",
    "two_factor.mail.login_device": "الجهاز",
    "two_factor.mail.login_ip": "عنوان IP",
    "two_factor.mail.login_time": "الوقت",
    "two_factor.mail.login_not_you": "إذا لم تكن أنت، غيّر كلمة المرور الآن وأخبر مسؤول النادي."
```

- [ ] **Step 8: Run tests**

Run: `php vendor/phpunit/phpunit/phpunit --filter CodeServicesTest`
Expected: 6 tests PASS. If `a_mail_failure_returns_false_and_leaves_no_code` cannot mock `Notification::send` because `notify()` goes through the dispatcher, replace its first two lines with:

```php
        $user = User::factory()->create();
        $this->mock(\Illuminate\Contracts\Notifications\Dispatcher::class)
            ->shouldReceive('send')->andThrow(new \RuntimeException('smtp down'));
```

- [ ] **Step 9: Commit**

```bash
git add app/Services/TwoFactor/EmailCodeService.php app/Services/TwoFactor/AuthenticatorService.php app/Services/TwoFactor/RecoveryCodeService.php app/Notifications/TwoFactorCodeNotification.php app/Notifications/NewLoginNotification.php resources/views/mail/two-factor-code.blade.php resources/views/mail/new-login.blade.php lang/ar.json lang/fr.json lang/en.json tests/Feature/TwoFactor/CodeServicesTest.php
git commit -m "feat(2fa): email, authenticator and recovery code services

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Login challenge

**Files:**
- Create: `app/Services/TwoFactor/TwoFactorGate.php`, `app/Services/TwoFactor/PendingLogin.php`, `app/Http/Controllers/Auth/Concerns/CompletesLogin.php`, `app/Http/Controllers/Auth/TwoFactorChallengeController.php`, `resources/js/Pages/Auth/TwoFactorChallenge.vue`
- Modify: `app/Http/Controllers/Auth/AuthenticatedSessionController.php`, `routes/auth.php`, `app/Services/Activity/ActivityAction.php`, `tests/Unit/ActivityRecorderTest.php:61`, `config/activity.php`, `lang/{ar,fr,en}/auth.php`, `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/TwoFactor/LoginChallengeTest.php`

**Interfaces:**
- Consumes: all Task 1–3 services; `ActivityRecorder::record(?User, string, ?Model = null, array = [])`.
- Produces:
  - `TwoFactorGate::enabled(): bool` (static; switch on and not desktop)
  - `TwoFactorGate::needsChallenge(User $user, Request $request): bool` (touches a matched device)
  - `PendingLogin::start(Request, User, bool $remember): void`, `PendingLogin::userId(Request): ?int`, `PendingLogin::remember(Request): bool`, `PendingLogin::clear(Request): void`; session keys `2fa.user_id`, `2fa.remember`, `2fa.started_at`, `2fa.email_sent`, `2fa.use`, `2fa.enroll_secret`
  - `CompletesLogin::finishLogin(Request $request, User $user): RedirectResponse`
  - Routes `two-factor.challenge` (GET), `two-factor.verify`, `two-factor.resend`, `two-factor.enroll` (POST)
  - Session flash `two_factor_recovery_codes` (list of strings), read by the profile page in Task 5
  - Activity codes `TWO_FACTOR_DEVICE_TRUSTED`, `TWO_FACTOR_RECOVERY_USED`, `TWO_FACTOR_METHOD_CHANGED`, `TWO_FACTOR_RESET`, `TWO_FACTOR_DEVICE_REVOKED`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TwoFactor/LoginChallengeTest.php`:

```php
<?php

namespace Tests\Feature\TwoFactor;

use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\NewLoginNotification;
use App\Notifications\TwoFactorCodeNotification;
use App\Services\Activity\ActivityAction;
use App\Services\TwoFactor\RecoveryCodeService;
use App\Services\TwoFactor\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class LoginChallengeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
        Notification::fake();
    }

    private function login(User $user, array $extra = [])
    {
        return $this->post('/login', ['username' => $user->username, 'password' => 'password'] + $extra);
    }

    private function emailedCode(User $user): string
    {
        return Notification::sent($user, TwoFactorCodeNotification::class)->last()->code;
    }

    #[Test]
    public function switch_off_logs_in_as_before(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $user = User::factory()->create();

        $this->login($user)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function desktop_never_asks(): void
    {
        config(['nativephp-internal.running' => true]);
        $user = User::factory()->create();

        $this->login($user)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function a_new_device_is_challenged_and_the_email_code_finishes_login(): void
    {
        $user = User::factory()->create();

        $this->login($user)->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->get(route('two-factor.challenge'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/TwoFactorChallenge')->where('channel', 'email'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 1);

        // A refresh does not send a second mail.
        $this->get(route('two-factor.challenge'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 1);

        $response = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)]);

        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $response->assertCookie(app(TrustedDeviceService::class)->cookieName());
        $this->assertSame(1, $user->trustedDevices()->count());
        $this->assertNotNull($user->fresh()->logged_in_at);
        Notification::assertSentTo($user, NewLoginNotification::class);
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::USER_LOGGED_IN)->exists());
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_DEVICE_TRUSTED)->exists());
    }

    #[Test]
    public function a_trusted_device_is_not_asked_again(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $token = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)])
            ->getCookie(app(TrustedDeviceService::class)->cookieName())->getValue();
        $this->post('/logout');

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), $token);
        $this->login($user)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function another_users_device_cookie_does_not_count(): void
    {
        $owner = User::factory()->create();
        $owner->trustedDevices()->create(['token_hash' => hash('sha256', 'tok'), 'label' => 'x', 'expires_at' => now()->addDay()]);
        $user = User::factory()->create();

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), 'tok');
        $this->login($user)->assertRedirect(route('two-factor.challenge'));
    }

    #[Test]
    public function five_wrong_codes_send_the_user_back_to_login(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $wrong = $this->emailedCode($user) === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('two-factor.verify'), ['code' => $wrong])->assertSessionHasErrors('code');
        }
        $this->post(route('two-factor.verify'), ['code' => $wrong])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[Test]
    public function an_old_pending_login_expires(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->travel(11)->minutes();

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    #[Test]
    public function the_challenge_page_needs_a_pending_login(): void
    {
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    #[Test]
    public function an_app_user_types_the_app_code(): void
    {
        $g = new Google2FA;
        $secret = $g->generateSecretKey(32);
        $user = User::factory()->create();
        $user->forceFill(['two_factor_method' => 'app', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->login($user);
        $this->get(route('two-factor.challenge'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('channel', 'app')->where('canUseEmail', true));
        Notification::assertNotSentTo($user, TwoFactorCodeNotification::class);

        $this->post(route('two-factor.verify'), ['code' => $g->getCurrentOtp($secret)])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function an_app_user_may_ask_for_an_email_code_instead(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_method' => 'app', 'two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        $this->login($user);
        $this->get(route('two-factor.challenge', ['use' => 'email']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('channel', 'email'));

        $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    #[Test]
    public function a_recovery_code_works_once_and_is_recorded(): void
    {
        $user = User::factory()->create();
        $codes = app(RecoveryCodeService::class)->generate($user);

        $this->login($user);
        $this->post(route('two-factor.verify'), ['recovery_code' => $codes[0]])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_RECOVERY_USED)->exists());
        $this->post('/logout');

        $this->login($user);
        $this->post(route('two-factor.verify'), ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    #[Test]
    public function a_user_without_email_links_an_app_and_gets_recovery_codes(): void
    {
        $user = User::factory()->create(['email' => 'nomail@local.invalid']);

        $this->login($user);
        $secret = null;
        $this->get(route('two-factor.challenge'))
            ->assertInertia(function (AssertableInertia $page) use (&$secret) {
                $page->where('channel', 'enroll')->has('enroll.qr')->has('enroll.secret');
                $secret = $page->toArray()['props']['enroll']['secret'];
            });

        $response = $this->post(route('two-factor.enroll'), ['code' => (new Google2FA)->getCurrentOtp($secret)]);

        $response->assertRedirect(route('profile.edit'));
        $response->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);
        $this->assertAuthenticatedAs($user);
        $this->assertSame('app', $user->fresh()->twoFactorChannel());
        $this->assertSame($secret, $user->fresh()->two_factor_secret);
        Notification::assertNotSentTo($user, NewLoginNotification::class);
    }

    #[Test]
    public function remember_me_survives_the_challenge(): void
    {
        $user = User::factory()->create();
        $this->login($user, ['remember' => 'on']);
        $this->get(route('two-factor.challenge'));

        $response = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)]);

        $response->assertCookie(\Auth::guard('web')->getRecallerName());
    }

    #[Test]
    public function a_user_disabled_between_password_and_code_is_refused(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $code = $this->emailedCode($user);
        $user->forceFill(['is_active' => false])->save();

        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    #[Test]
    public function resend_respects_the_cooldown(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));

        $this->post(route('two-factor.resend'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 1);

        $this->travel(61)->seconds();
        $this->post(route('two-factor.resend'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 2);
    }

    #[Test]
    public function log_in_as_does_not_challenge(): void
    {
        $admin = User::factory()->create(['privileges' => ['superadmin']]);
        $target = User::factory()->create();

        $this->actingAs($admin)->post(route('users.impersonate', $target))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($target);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `php vendor/phpunit/phpunit/phpunit --filter LoginChallengeTest`
Expected: FAIL — `Route [two-factor.challenge] not defined`.

- [ ] **Step 3: Activity codes**

In `app/Services/Activity/ActivityAction.php`:

1. After `const PASSWORD_CHANGED = 'password_changed';` add:

```php

    const TWO_FACTOR_DEVICE_TRUSTED = 'two_factor_device_trusted';

    const TWO_FACTOR_RECOVERY_USED = 'two_factor_recovery_used';

    const TWO_FACTOR_METHOD_CHANGED = 'two_factor_method_changed';

    const TWO_FACTOR_RESET = 'two_factor_reset';

    const TWO_FACTOR_DEVICE_REVOKED = 'two_factor_device_revoked';
```

2. In `ALL`, right after `self::PASSWORD_CHANGED,` add the five `self::TWO_FACTOR_*` entries in the same order.

3. In `AREAS['access']`, right after `self::PASSWORD_CHANGED,` add the same five entries.

In `tests/Unit/ActivityRecorderTest.php`, change `$this->assertCount(140, ActivityAction::ALL);` to `$this->assertCount(145, ActivityAction::ALL);`.

In `config/activity.php`, after `'password.update' => ActivityAction::PASSWORD_CHANGED,` add:

```php
    'users.two-factor-reset' => ActivityAction::TWO_FACTOR_RESET,
```

(The other four codes are recorded explicitly in controllers, because their routes are guest routes or have no subject worth naming.)

- [ ] **Step 4: Gate, pending login, shared login end**

`app/Services/TwoFactor/TwoFactorGate.php`:

```php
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
```

`app/Services/TwoFactor/PendingLogin.php`:

```php
<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Http\Request;

/** The sign-in between "password right" and "code right", kept in the session for 10 minutes. */
final class PendingLogin
{
    public const MAX_AGE_SECONDS = 600;

    public static function start(Request $request, User $user, bool $remember): void
    {
        $request->session()->put('2fa', [
            'user_id' => $user->id,
            'remember' => $remember,
            'started_at' => now()->timestamp,
        ]);
    }

    public static function userId(Request $request): ?int
    {
        $pending = $request->session()->get('2fa');

        if (! is_array($pending) || ! isset($pending['user_id'], $pending['started_at'])) {
            return null;
        }
        if ($pending['started_at'] < now()->timestamp - self::MAX_AGE_SECONDS) {
            return null;
        }

        return (int) $pending['user_id'];
    }

    public static function remember(Request $request): bool
    {
        return (bool) $request->session()->get('2fa.remember', false);
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget('2fa');
    }
}
```

`app/Http/Controllers/Auth/Concerns/CompletesLogin.php`:

```php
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
```

- [ ] **Step 5: Login controller**

Replace `store()` in `app/Http/Controllers/Auth/AuthenticatedSessionController.php` (keep `create()` and `destroy()`), add `use App\Http\Controllers\Auth\Concerns\CompletesLogin;`, `use App\Services\TwoFactor\PendingLogin;`, `use App\Services\TwoFactor\TwoFactorGate;`, and `use CompletesLogin;` inside the class. Remove now-unused imports only if nothing else in the file uses them (`ActivityAction`/`ActivityRecorder` are still used by `destroy()`).

```php
    /**
     * Handle an incoming authentication request. A browser that is not trusted
     * yet must confirm with a two-step code before the sign-in counts.
     */
    public function store(LoginRequest $request, TwoFactorGate $gate): RedirectResponse
    {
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
```

- [ ] **Step 6: Challenge controller**

`app/Http/Controllers/Auth/TwoFactorChallengeController.php`:

```php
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
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
            if (! $request->session()->get('2fa.email_sent') && $this->email->secondsUntilNextSend($user) === 0) {
                $sent = $this->email->send($user);
                $request->session()->put('2fa.email_sent', $sent);
                $props['mailFailed'] = ! $sent;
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
        $this->ensureNotLocked($request, $user);

        if ($request->filled('recovery_code')) {
            if (! $this->recovery->consume($user, (string) $request->input('recovery_code'))) {
                $this->wrongCode($request, $user, 'recovery_code');
            }

            return $this->complete($request, $user, usedRecovery: true);
        }

        $code = (string) $request->input('code');
        $ok = match ($this->channel($request, $user)) {
            'app' => $this->app->verify($user, (string) $user->two_factor_secret, $code),
            'email' => $this->email->verify($user, $code),
            default => false,
        };
        if (! $ok) {
            $this->wrongCode($request, $user, 'code');
        }

        return $this->complete($request, $user);
    }

    public function resend(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);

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
        $this->ensureNotLocked($request, $user);

        if (! $this->app->verify($user, $secret, (string) $request->input('code'))) {
            $this->wrongCode($request, $user, 'code');
        }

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

    private function ensureNotLocked(Request $request, User $user): void
    {
        if (RateLimiter::tooManyAttempts($this->limiterKey($user), self::MAX_WRONG)) {
            $this->sendBackToLogin($request);
        }
    }

    private function wrongCode(Request $request, User $user, string $field): never
    {
        RateLimiter::hit($this->limiterKey($user), PendingLogin::MAX_AGE_SECONDS);

        if (RateLimiter::tooManyAttempts($this->limiterKey($user), self::MAX_WRONG)) {
            $this->sendBackToLogin($request);
        }

        throw ValidationException::withMessages([$field => trans('auth.two_factor_invalid')]);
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
```

- [ ] **Step 7: Routes**

In `routes/auth.php`, add `use App\Http\Controllers\Auth\TwoFactorChallengeController;` and, inside the existing `Route::middleware('guest')->group(...)` after the `login` POST route:

```php

    // Second step of a sign-in from a browser that is not trusted yet.
    Route::middleware('throttle:20,1')->group(function () {
        Route::get('two-factor', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
        Route::post('two-factor', [TwoFactorChallengeController::class, 'store'])->name('two-factor.verify');
        Route::post('two-factor/resend', [TwoFactorChallengeController::class, 'resend'])->name('two-factor.resend');
        Route::post('two-factor/enroll', [TwoFactorChallengeController::class, 'enroll'])->name('two-factor.enroll');
    });
```

- [ ] **Step 8: Server error strings**

Add to the returned array in each file:

`lang/en/auth.php`:

```php
    'two_factor_invalid' => 'This code is not right or has expired.',
    'two_factor_too_many' => 'Too many wrong codes. Sign in again in 10 minutes.',
```

`lang/fr/auth.php`:

```php
    'two_factor_invalid' => "Ce code n'est pas bon ou a expiré.",
    'two_factor_too_many' => 'Trop de codes erronés. Reconnectez-vous dans 10 minutes.',
```

`lang/ar/auth.php`:

```php
    'two_factor_invalid' => 'هذا الرمز غير صحيح أو انتهت صلاحيته.',
    'two_factor_too_many' => 'رموز خاطئة كثيرة. أعد الدخول بعد 10 دقائق.',
```

- [ ] **Step 9: Client strings**

Add to each `resources/js/i18n/*.json` (insert only):

`en.json`:

```json
    "activity.action.two_factor_device_trusted": "Devices trusted (two-step sign-in)",
    "activity.action.two_factor_recovery_used": "Recovery codes used",
    "activity.action.two_factor_method_changed": "Two-step method changed",
    "activity.action.two_factor_reset": "Two-step sign-in reset",
    "activity.action.two_factor_device_revoked": "Trusted devices removed",
    "two_factor.title": "Two-step sign-in",
    "two_factor.email_intro": "We sent a 6-digit code to {email}. Type it below.",
    "two_factor.app_intro": "Open your authenticator app and type the 6-digit code for ASIREM.",
    "two_factor.recovery_intro": "Type one of your recovery codes. Each code works once.",
    "two_factor.enroll_intro": "Your account has no email. Scan this QR code with an authenticator app (Google Authenticator, Microsoft Authenticator), then type the 6-digit code it shows.",
    "two_factor.manual_key": "Cannot scan? Type this key in the app:",
    "two_factor.code_label": "Code",
    "two_factor.recovery_label": "Recovery code",
    "two_factor.verify": "Confirm",
    "two_factor.confirm": "Link the app",
    "two_factor.resend": "Send a new code",
    "two_factor.resend_in": "Send a new code in {seconds} s",
    "two_factor.mail_failed": "The email could not be sent. Use your authenticator app or a recovery code, or ask the club administrator.",
    "two_factor.use_email": "Send me a code by email instead",
    "two_factor.use_app": "Use my authenticator app instead",
    "two_factor.use_recovery": "Use a recovery code",
    "two_factor.use_code": "Use a code instead",
    "two_factor.back_to_login": "Back to sign-in"
```

`fr.json`:

```json
    "activity.action.two_factor_device_trusted": "Appareils approuvés (connexion en deux étapes)",
    "activity.action.two_factor_recovery_used": "Codes de secours utilisés",
    "activity.action.two_factor_method_changed": "Méthode en deux étapes modifiée",
    "activity.action.two_factor_reset": "Connexion en deux étapes réinitialisée",
    "activity.action.two_factor_device_revoked": "Appareils approuvés retirés",
    "two_factor.title": "Connexion en deux étapes",
    "two_factor.email_intro": "Nous avons envoyé un code à 6 chiffres à {email}. Saisissez-le ci-dessous.",
    "two_factor.app_intro": "Ouvrez votre application d'authentification et saisissez le code à 6 chiffres d'ASIREM.",
    "two_factor.recovery_intro": "Saisissez un de vos codes de secours. Chaque code ne sert qu'une fois.",
    "two_factor.enroll_intro": "Votre compte n'a pas d'e-mail. Scannez ce code QR avec une application d'authentification (Google Authenticator, Microsoft Authenticator), puis saisissez le code à 6 chiffres affiché.",
    "two_factor.manual_key": "Impossible de scanner ? Saisissez cette clé dans l'application :",
    "two_factor.code_label": "Code",
    "two_factor.recovery_label": "Code de secours",
    "two_factor.verify": "Confirmer",
    "two_factor.confirm": "Lier l'application",
    "two_factor.resend": "Envoyer un nouveau code",
    "two_factor.resend_in": "Nouveau code dans {seconds} s",
    "two_factor.mail_failed": "L'e-mail n'a pas pu être envoyé. Utilisez votre application d'authentification ou un code de secours, ou contactez le responsable du club.",
    "two_factor.use_email": "Recevoir plutôt un code par e-mail",
    "two_factor.use_app": "Utiliser plutôt mon application",
    "two_factor.use_recovery": "Utiliser un code de secours",
    "two_factor.use_code": "Utiliser plutôt un code",
    "two_factor.back_to_login": "Retour à la connexion"
```

`ar.json`:

```json
    "activity.action.two_factor_device_trusted": "أجهزة موثوقة (الدخول بخطوتين)",
    "activity.action.two_factor_recovery_used": "رموز الاسترداد المستعملة",
    "activity.action.two_factor_method_changed": "تغيير طريقة الدخول بخطوتين",
    "activity.action.two_factor_reset": "إعادة تعيين الدخول بخطوتين",
    "activity.action.two_factor_device_revoked": "حذف أجهزة موثوقة",
    "two_factor.title": "الدخول بخطوتين",
    "two_factor.email_intro": "أرسلنا رمزاً من 6 أرقام إلى {email}. اكتبه في الأسفل.",
    "two_factor.app_intro": "افتح تطبيق المصادقة واكتب رمز ASIREM المكوّن من 6 أرقام.",
    "two_factor.recovery_intro": "اكتب أحد رموز الاسترداد. كل رمز يعمل مرة واحدة.",
    "two_factor.enroll_intro": "حسابك بدون بريد إلكتروني. امسح رمز QR هذا بتطبيق مصادقة (Google Authenticator أو Microsoft Authenticator)، ثم اكتب الرمز المكوّن من 6 أرقام.",
    "two_factor.manual_key": "لا تستطيع المسح؟ اكتب هذا المفتاح في التطبيق:",
    "two_factor.code_label": "الرمز",
    "two_factor.recovery_label": "رمز الاسترداد",
    "two_factor.verify": "تأكيد",
    "two_factor.confirm": "ربط التطبيق",
    "two_factor.resend": "إرسال رمز جديد",
    "two_factor.resend_in": "إرسال رمز جديد بعد {seconds} ث",
    "two_factor.mail_failed": "تعذّر إرسال البريد. استعمل تطبيق المصادقة أو رمز استرداد، أو اتصل بمسؤول النادي.",
    "two_factor.use_email": "أرسل لي رمزاً بالبريد بدلاً من ذلك",
    "two_factor.use_app": "استعمل تطبيق المصادقة بدلاً من ذلك",
    "two_factor.use_recovery": "استعمل رمز استرداد",
    "two_factor.use_code": "استعمل رمزاً بدلاً من ذلك",
    "two_factor.back_to_login": "العودة إلى الدخول"
```

- [ ] **Step 10: Challenge page**

`resources/js/Pages/Auth/TwoFactorChallenge.vue`:

```vue
<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    channel: { type: String, required: true }, // app | email | enroll
    canUseEmail: { type: Boolean, default: false },
    canUseApp: { type: Boolean, default: false },
    mailFailed: { type: Boolean, default: false },
    resendIn: { type: Number, default: 0 },
    maskedEmail: { type: String, default: null },
    enroll: { type: Object, default: null }, // { qr: '<svg…>', secret }
});

const useRecovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });
const enrollForm = useForm({ code: '' });

// Countdown before "Send a new code" is allowed again.
const wait = ref(props.resendIn);
watch(() => props.resendIn, (v) => { wait.value = v; });
let timer = null;
onMounted(() => { timer = setInterval(() => { if (wait.value > 0) wait.value--; }, 1000); });
onBeforeUnmount(() => clearInterval(timer));

function submit() {
    form
        .transform((data) => (useRecovery.value ? { recovery_code: data.recovery_code } : { code: data.code }))
        .post(route('two-factor.verify'), { onFinish: () => form.reset() });
}

function submitEnroll() {
    enrollForm.post(route('two-factor.enroll'), { onFinish: () => enrollForm.reset() });
}

function resend() {
    router.post(route('two-factor.resend'), {}, { preserveScroll: true });
}

function toggleRecovery() {
    useRecovery.value = !useRecovery.value;
    form.clearErrors();
}

const linkClass = 'font-semibold text-primary-700 hover:underline disabled:opacity-50 dark:text-primary-300';
</script>

<template>
    <GuestLayout>
        <Head :title="t('two_factor.title')" />

        <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ t('two_factor.title') }}</h1>

        <template v-if="channel === 'enroll'">
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.enroll_intro') }}</p>
            <!-- Server-drawn SVG (bacon-qr-code), never user input. -->
            <div class="mt-4 flex justify-center rounded-lg bg-white p-3" v-html="enroll.qr" />
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ t('two_factor.manual_key') }}</p>
            <p dir="ltr" class="mt-1 select-all break-all rounded bg-slate-100 px-2 py-1 text-center font-mono text-sm dark:bg-slate-800 dark:text-slate-100">{{ enroll.secret }}</p>

            <form class="mt-4" @submit.prevent="submitEnroll">
                <InputLabel for="enroll_code" :value="t('two_factor.code_label')" />
                <TextInput id="enroll_code" v-model="enrollForm.code" class="mt-1 block w-full text-center tracking-widest"
                    inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" required autofocus />
                <InputError class="mt-2" :message="enrollForm.errors.code" />
                <div class="mt-4 flex justify-end">
                    <PrimaryButton :disabled="enrollForm.processing">{{ t('two_factor.confirm') }}</PrimaryButton>
                </div>
            </form>
        </template>

        <template v-else>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                <template v-if="useRecovery">{{ t('two_factor.recovery_intro') }}</template>
                <template v-else-if="channel === 'email'">{{ t('two_factor.email_intro', { email: maskedEmail }) }}</template>
                <template v-else>{{ t('two_factor.app_intro') }}</template>
            </p>

            <p v-if="mailFailed && channel === 'email' && !useRecovery"
                class="mt-3 rounded bg-rose-50 p-2 text-sm text-rose-700 dark:bg-rose-500/10 dark:text-rose-300">
                {{ t('two_factor.mail_failed') }}
            </p>

            <form class="mt-4" @submit.prevent="submit">
                <template v-if="useRecovery">
                    <InputLabel for="recovery_code" :value="t('two_factor.recovery_label')" />
                    <TextInput id="recovery_code" v-model="form.recovery_code" class="mt-1 block w-full text-center font-mono"
                        dir="ltr" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus />
                    <InputError class="mt-2" :message="form.errors.recovery_code" />
                </template>
                <template v-else>
                    <InputLabel for="code" :value="t('two_factor.code_label')" />
                    <TextInput id="code" v-model="form.code" class="mt-1 block w-full text-center tracking-widest"
                        inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" required autofocus />
                    <InputError class="mt-2" :message="form.errors.code" />
                </template>
                <div class="mt-4 flex justify-end">
                    <PrimaryButton :disabled="form.processing">{{ t('two_factor.verify') }}</PrimaryButton>
                </div>
            </form>

            <div class="mt-6 space-y-2 text-center text-sm">
                <p v-if="channel === 'email' && !useRecovery">
                    <button type="button" :class="linkClass" :disabled="wait > 0" @click="resend">
                        {{ wait > 0 ? t('two_factor.resend_in', { seconds: wait }) : t('two_factor.resend') }}
                    </button>
                </p>
                <p v-if="canUseEmail && !useRecovery">
                    <Link :href="route('two-factor.challenge', { use: 'email' })" :class="linkClass">{{ t('two_factor.use_email') }}</Link>
                </p>
                <p v-if="canUseApp && !useRecovery">
                    <Link :href="route('two-factor.challenge', { use: 'app' })" :class="linkClass">{{ t('two_factor.use_app') }}</Link>
                </p>
                <p>
                    <button type="button" :class="linkClass" @click="toggleRecovery">
                        {{ useRecovery ? t('two_factor.use_code') : t('two_factor.use_recovery') }}
                    </button>
                </p>
            </div>
        </template>

        <p class="mt-6 text-center text-sm">
            <Link :href="route('login')" class="text-gray-500 hover:underline dark:text-gray-400">{{ t('two_factor.back_to_login') }}</Link>
        </p>
    </GuestLayout>
</template>
```

- [ ] **Step 11: Run tests**

Run: `php vendor/phpunit/phpunit/phpunit --filter "LoginChallengeTest|AuthenticationTest|ActivityRecorderTest|ActivityCoverageTest"`
Expected: all PASS. `ActivityCoverageTest` may report `two_factor_reset` / `two_factor_device_revoked` as never recorded until Task 5–6: `TWO_FACTOR_RESET` is already in `config/activity.php` (counts); if `TWO_FACTOR_DEVICE_REVOKED` fails here, that is expected and fixed in Task 5 — note it and continue.

- [ ] **Step 12: Build and i18n check**

Run: `npm run i18n:check && npm run build`
Expected: no missing keys; build succeeds.

- [ ] **Step 13: Commit**

```bash
git add app/Services/TwoFactor/TwoFactorGate.php app/Services/TwoFactor/PendingLogin.php app/Http/Controllers/Auth/Concerns/CompletesLogin.php app/Http/Controllers/Auth/TwoFactorChallengeController.php app/Http/Controllers/Auth/AuthenticatedSessionController.php routes/auth.php app/Services/Activity/ActivityAction.php tests/Unit/ActivityRecorderTest.php config/activity.php lang/ar/auth.php lang/fr/auth.php lang/en/auth.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json resources/js/Pages/Auth/TwoFactorChallenge.vue tests/Feature/TwoFactor/LoginChallengeTest.php
git commit -m "feat(2fa): code challenge after the password on untrusted browsers

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Profile Security section

**Files:**
- Create: `app/Http/Middleware/EnsureTwoFactorEnabled.php`, `app/Services/TwoFactor/SecuritySummary.php`, `app/Http/Controllers/Profile/TwoFactorController.php`, `resources/js/Pages/Profile/Partials/TwoFactorSection.vue`
- Modify: `bootstrap/app.php`, `routes/web.php` (after the `profile.activity` route, ~line 212), `config/permissions.php` (`unguarded`), `app/Http/Controllers/ProfileController.php`, `app/Http/Controllers/Auth/PasswordController.php`, `resources/js/Pages/Profile/Edit.vue`, `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/TwoFactor/ProfileTwoFactorTest.php`

**Interfaces:**
- Consumes: `TwoFactorGate::enabled()`, `AuthenticatorService`, `RecoveryCodeService`, `TrustedDeviceService`, session flash `two_factor_recovery_codes`.
- Produces: middleware alias `two-factor`; `SecuritySummary::for(Request $request): array` with keys `channel, hasRealEmail, appConfirmed, recoveryLeft, setup ({qr, secret}|null), devices (list of {id,label,ip,last_used_at,expires_at,current})`; `profile.edit` props `twoFactor` (array|null) and `recoveryCodes` (list|null); routes `profile.two-factor.method|app.start|app.cancel|app.confirm|recovery-codes|devices.destroy|devices.destroy-others`.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TwoFactor/ProfileTwoFactorTest.php`:

```php
<?php

namespace Tests\Feature\TwoFactor;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\TwoFactor\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ProfileTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
    }

    #[Test]
    public function the_section_is_hidden_and_routes_404_when_the_switch_is_off(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactor', null));
        $this->actingAs($user)->post(route('profile.two-factor.app.start'))->assertNotFound();
    }

    #[Test]
    public function the_profile_shows_the_summary(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('twoFactor.channel', 'email')
                ->where('twoFactor.hasRealEmail', true)
                ->where('twoFactor.appConfirmed', false)
                ->where('twoFactor.recoveryLeft', 0)
                ->where('twoFactor.setup', null)
                ->has('twoFactor.devices', 0));
    }

    #[Test]
    public function setting_up_the_app_needs_a_right_code_and_gives_recovery_codes(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.two-factor.app.start'))->assertRedirect();

        $secret = null;
        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(function (AssertableInertia $page) use (&$secret) {
                $page->has('twoFactor.setup.qr');
                $secret = $page->toArray()['props']['twoFactor']['setup']['secret'];
            });
        $this->assertNull($user->fresh()->two_factor_secret, 'nothing saved before confirm');

        $this->actingAs($user)->post(route('profile.two-factor.app.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');

        $this->actingAs($user)->post(route('profile.two-factor.app.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);

        $fresh = $user->fresh();
        $this->assertSame($secret, $fresh->two_factor_secret);
        $this->assertSame('app', $fresh->twoFactorChannel());
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_METHOD_CHANGED)->exists());
    }

    #[Test]
    public function setup_can_be_cancelled(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.two-factor.app.start'));
        $this->actingAs($user)->delete(route('profile.two-factor.app.cancel'));

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactor.setup', null));
    }

    #[Test]
    public function switching_method_checks_what_the_user_has(): void
    {
        $user = User::factory()->create(['email' => 'x@local.invalid']);
        $this->actingAs($user)->post(route('profile.two-factor.method'), ['method' => 'email'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('profile.two-factor.method'), ['method' => 'app'])->assertSessionHas('error');

        $other = User::factory()->create();
        $other->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($other)->post(route('profile.two-factor.method'), ['method' => 'app'])->assertSessionHas('success');
        $this->assertSame('app', $other->fresh()->twoFactorChannel());
        $this->actingAs($other)->post(route('profile.two-factor.method'), ['method' => 'email']);
        $this->assertSame('email', $other->fresh()->twoFactorChannel());
    }

    #[Test]
    public function new_recovery_codes_need_the_current_password(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.two-factor.recovery-codes'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->actingAs($user)->post(route('profile.two-factor.recovery-codes'), ['password' => 'password'])
            ->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);
    }

    #[Test]
    public function devices_can_be_removed_one_by_one_or_all_others(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $make = fn (User $u, string $t) => $u->trustedDevices()->create(['token_hash' => hash('sha256', $t), 'label' => $t, 'expires_at' => now()->addDay()]);
        $current = $make($user, 'cur');
        $a = $make($user, 'a');
        $make($user, 'b');
        $foreign = $make($other, 'f');

        $this->actingAs($user)->delete(route('profile.two-factor.devices.destroy', $foreign))->assertNotFound();
        $this->actingAs($user)->delete(route('profile.two-factor.devices.destroy', $a))->assertSessionHas('success');
        $this->assertModelMissing($a);
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_DEVICE_REVOKED)->exists());

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), 'cur');
        $this->actingAs($user)->delete(route('profile.two-factor.devices.destroy-others'));
        $this->assertSame([$current->id], $user->trustedDevices()->pluck('id')->all());
    }

    #[Test]
    public function changing_the_password_removes_the_other_devices(): void
    {
        $user = User::factory()->create();
        $make = fn (string $t) => $user->trustedDevices()->create(['token_hash' => hash('sha256', $t), 'label' => $t, 'expires_at' => now()->addDay()]);
        $current = $make('cur');
        $make('old');

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), 'cur');
        $this->actingAs($user)->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();

        $this->assertSame([$current->id], $user->trustedDevices()->pluck('id')->all());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `php vendor/phpunit/phpunit/phpunit --filter ProfileTwoFactorTest`
Expected: FAIL — `Route [profile.two-factor.app.start] not defined`.

- [ ] **Step 3: Middleware**

`app/Http/Middleware/EnsureTwoFactorEnabled.php`:

```php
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
```

In `bootstrap/app.php` add `use App\Http\Middleware\EnsureTwoFactorEnabled;` and in the `$middleware->alias([...])` array add:

```php
            'two-factor' => EnsureTwoFactorEnabled::class,
```

- [ ] **Step 4: SecuritySummary**

`app/Services/TwoFactor/SecuritySummary.php`:

```php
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
```

- [ ] **Step 5: Profile controller for 2FA**

`app/Http/Controllers/Profile/TwoFactorController.php`:

```php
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
```

- [ ] **Step 6: Routes and permissions**

In `routes/web.php`, add `use App\Http\Controllers\Profile\TwoFactorController;` with the other imports, and right after the `profile.activity` route:

```php
    // Profile → Security: own two-step sign-in (self-only, unguarded; 404 while the switch is off).
    Route::middleware('two-factor')->prefix('profile/two-factor')->name('profile.two-factor.')->group(function () {
        Route::post('/method', [TwoFactorController::class, 'method'])->name('method');
        Route::post('/app', [TwoFactorController::class, 'startApp'])->name('app.start');
        Route::delete('/app', [TwoFactorController::class, 'cancelApp'])->name('app.cancel');
        Route::post('/app/confirm', [TwoFactorController::class, 'confirmApp'])->name('app.confirm');
        Route::post('/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('recovery-codes');
        Route::delete('/devices', [TwoFactorController::class, 'destroyOtherDevices'])->name('devices.destroy-others');
        Route::delete('/devices/{device}', [TwoFactorController::class, 'destroyDevice'])->name('devices.destroy');
    });
```

In `config/permissions.php`, extend the `'unguarded'` first line so it reads:

```php
        'dashboard', 'profile.edit', 'profile.update', 'profile.destroy', 'profile.activity',
        'profile.two-factor.method', 'profile.two-factor.app.start', 'profile.two-factor.app.cancel',
        'profile.two-factor.app.confirm', 'profile.two-factor.recovery-codes',
        'profile.two-factor.devices.destroy', 'profile.two-factor.devices.destroy-others',
```

- [ ] **Step 7: ProfileController and PasswordController**

In `app/Http/Controllers/ProfileController.php` add `use App\Services\TwoFactor\SecuritySummary;` and `use App\Services\TwoFactor\TwoFactorGate;`, and change `edit()` to:

```php
    public function edit(Request $request, SecuritySummary $security): Response
    {
        return Inertia::render('Profile/Edit', [
            'status' => session('status'),
            'twoFactor' => TwoFactorGate::enabled() ? $security->for($request) : null,
            // Shown once, right after they are made.
            'recoveryCodes' => session('two_factor_recovery_codes'),
        ]);
    }
```

In `app/Http/Controllers/Auth/PasswordController.php` add `use App\Services\TwoFactor\TrustedDeviceService;` and change `update()` to:

```php
    public function update(Request $request, TrustedDeviceService $devices): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        // A new password means old browsers must prove themselves again.
        $devices->revokeOthers($user, $devices->current($user, $request));

        return back();
    }
```

- [ ] **Step 8: Client strings for the section**

Add to each `resources/js/i18n/*.json` (insert only):

`en.json`:

```json
    "two_factor.security.title": "Two-step sign-in",
    "two_factor.security.hint": "On a new device, you type a code after your password.",
    "two_factor.security.method_label": "Where your code comes from",
    "two_factor.security.method_email": "By email",
    "two_factor.security.method_app": "Authenticator app",
    "two_factor.security.email_unavailable": "Your account has no email: ask the club administrator to add one.",
    "two_factor.security.app_setup": "Set up the app",
    "two_factor.security.app_redo": "Link a new phone",
    "two_factor.security.app_setup_intro": "Scan this QR code with an authenticator app, then type the 6-digit code it shows.",
    "two_factor.security.manual_key": "Cannot scan? Type this key in the app:",
    "two_factor.security.code_label": "Code",
    "two_factor.security.confirm": "Confirm",
    "two_factor.security.cancel": "Cancel",
    "two_factor.security.recovery_title": "Recovery codes",
    "two_factor.security.recovery_hint": "Use one if you lose your phone or cannot get the email. Each code works once.",
    "two_factor.security.recovery_left": "Codes left: {count}",
    "two_factor.security.recovery_none": "No codes left: make new ones.",
    "two_factor.security.recovery_new": "Make new codes",
    "two_factor.security.recovery_save_now": "Save these codes now (print or copy them). They will not be shown again.",
    "two_factor.security.password_label": "Your current password",
    "two_factor.security.copy": "Copy",
    "two_factor.security.copied": "Copied",
    "two_factor.security.print": "Print",
    "two_factor.security.devices_title": "Trusted devices",
    "two_factor.security.devices_empty": "No trusted device.",
    "two_factor.security.device_this": "This device",
    "two_factor.security.col_device": "Device",
    "two_factor.security.col_ip": "IP",
    "two_factor.security.col_last_used": "Last used",
    "two_factor.security.col_expires": "Trusted until",
    "two_factor.security.device_remove": "Remove",
    "two_factor.security.devices_remove_others": "Remove all other devices",
    "flash.two_factor_no_email": "Your account has no email.",
    "flash.two_factor_app_first": "Set up the authenticator app first.",
    "flash.two_factor_method_saved": "Two-step method saved.",
    "flash.two_factor_app_confirmed": "Authenticator app linked.",
    "flash.two_factor_device_removed": "Device removed.",
    "flash.two_factor_devices_removed": "Other devices removed."
```

`fr.json`:

```json
    "two_factor.security.title": "Connexion en deux étapes",
    "two_factor.security.hint": "Sur un nouvel appareil, vous saisissez un code après votre mot de passe.",
    "two_factor.security.method_label": "D'où vient votre code",
    "two_factor.security.method_email": "Par e-mail",
    "two_factor.security.method_app": "Application d'authentification",
    "two_factor.security.email_unavailable": "Votre compte n'a pas d'e-mail : demandez au responsable du club d'en ajouter un.",
    "two_factor.security.app_setup": "Configurer l'application",
    "two_factor.security.app_redo": "Lier un nouveau téléphone",
    "two_factor.security.app_setup_intro": "Scannez ce code QR avec une application d'authentification, puis saisissez le code à 6 chiffres affiché.",
    "two_factor.security.manual_key": "Impossible de scanner ? Saisissez cette clé dans l'application :",
    "two_factor.security.code_label": "Code",
    "two_factor.security.confirm": "Confirmer",
    "two_factor.security.cancel": "Annuler",
    "two_factor.security.recovery_title": "Codes de secours",
    "two_factor.security.recovery_hint": "Utilisez-en un si vous perdez votre téléphone ou ne recevez pas l'e-mail. Chaque code ne sert qu'une fois.",
    "two_factor.security.recovery_left": "Codes restants : {count}",
    "two_factor.security.recovery_none": "Plus aucun code : créez-en de nouveaux.",
    "two_factor.security.recovery_new": "Créer de nouveaux codes",
    "two_factor.security.recovery_save_now": "Enregistrez ces codes maintenant (imprimez-les ou copiez-les). Ils ne seront plus affichés.",
    "two_factor.security.password_label": "Votre mot de passe actuel",
    "two_factor.security.copy": "Copier",
    "two_factor.security.copied": "Copié",
    "two_factor.security.print": "Imprimer",
    "two_factor.security.devices_title": "Appareils approuvés",
    "two_factor.security.devices_empty": "Aucun appareil approuvé.",
    "two_factor.security.device_this": "Cet appareil",
    "two_factor.security.col_device": "Appareil",
    "two_factor.security.col_ip": "IP",
    "two_factor.security.col_last_used": "Dernière utilisation",
    "two_factor.security.col_expires": "Approuvé jusqu'au",
    "two_factor.security.device_remove": "Retirer",
    "two_factor.security.devices_remove_others": "Retirer tous les autres appareils",
    "flash.two_factor_no_email": "Votre compte n'a pas d'e-mail.",
    "flash.two_factor_app_first": "Configurez d'abord l'application d'authentification.",
    "flash.two_factor_method_saved": "Méthode en deux étapes enregistrée.",
    "flash.two_factor_app_confirmed": "Application d'authentification liée.",
    "flash.two_factor_device_removed": "Appareil retiré.",
    "flash.two_factor_devices_removed": "Autres appareils retirés."
```

`ar.json`:

```json
    "two_factor.security.title": "الدخول بخطوتين",
    "two_factor.security.hint": "على جهاز جديد، تكتب رمزاً بعد كلمة المرور.",
    "two_factor.security.method_label": "من أين يأتي الرمز",
    "two_factor.security.method_email": "بالبريد الإلكتروني",
    "two_factor.security.method_app": "تطبيق المصادقة",
    "two_factor.security.email_unavailable": "حسابك بدون بريد إلكتروني: اطلب من مسؤول النادي إضافته.",
    "two_factor.security.app_setup": "إعداد التطبيق",
    "two_factor.security.app_redo": "ربط هاتف جديد",
    "two_factor.security.app_setup_intro": "امسح رمز QR هذا بتطبيق مصادقة، ثم اكتب الرمز المكوّن من 6 أرقام.",
    "two_factor.security.manual_key": "لا تستطيع المسح؟ اكتب هذا المفتاح في التطبيق:",
    "two_factor.security.code_label": "الرمز",
    "two_factor.security.confirm": "تأكيد",
    "two_factor.security.cancel": "إلغاء",
    "two_factor.security.recovery_title": "رموز الاسترداد",
    "two_factor.security.recovery_hint": "استعمل واحداً إذا ضاع هاتفك أو لم يصلك البريد. كل رمز يعمل مرة واحدة.",
    "two_factor.security.recovery_left": "الرموز المتبقية: {count}",
    "two_factor.security.recovery_none": "لم يبق أي رمز: أنشئ رموزاً جديدة.",
    "two_factor.security.recovery_new": "إنشاء رموز جديدة",
    "two_factor.security.recovery_save_now": "احفظ هذه الرموز الآن (اطبعها أو انسخها). لن تظهر مرة أخرى.",
    "two_factor.security.password_label": "كلمة المرور الحالية",
    "two_factor.security.copy": "نسخ",
    "two_factor.security.copied": "تم النسخ",
    "two_factor.security.print": "طباعة",
    "two_factor.security.devices_title": "الأجهزة الموثوقة",
    "two_factor.security.devices_empty": "لا يوجد جهاز موثوق.",
    "two_factor.security.device_this": "هذا الجهاز",
    "two_factor.security.col_device": "الجهاز",
    "two_factor.security.col_ip": "IP",
    "two_factor.security.col_last_used": "آخر استعمال",
    "two_factor.security.col_expires": "موثوق حتى",
    "two_factor.security.device_remove": "حذف",
    "two_factor.security.devices_remove_others": "حذف كل الأجهزة الأخرى",
    "flash.two_factor_no_email": "حسابك بدون بريد إلكتروني.",
    "flash.two_factor_app_first": "أعدّ تطبيق المصادقة أولاً.",
    "flash.two_factor_method_saved": "تم حفظ طريقة الدخول بخطوتين.",
    "flash.two_factor_app_confirmed": "تم ربط تطبيق المصادقة.",
    "flash.two_factor_device_removed": "تم حذف الجهاز.",
    "flash.two_factor_devices_removed": "تم حذف الأجهزة الأخرى."
```

- [ ] **Step 9: Security section component**

`resources/js/Pages/Profile/Partials/TwoFactorSection.vue`:

```vue
<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t, locale } = useI18n();

const props = defineProps({
    twoFactor: { type: Object, required: true },
    recoveryCodes: { type: Array, default: null },
});

const confirmForm = useForm({ code: '' });
const recoveryForm = useForm({ password: '' });
const askPassword = ref(false);
const copied = ref(false);

const opts = { preserveScroll: true };

function setMethod(method) {
    router.post(route('profile.two-factor.method'), { method }, opts);
}
function startApp() {
    router.post(route('profile.two-factor.app.start'), {}, opts);
}
function cancelApp() {
    router.delete(route('profile.two-factor.app.cancel'), opts);
}
function confirmApp() {
    confirmForm.post(route('profile.two-factor.app.confirm'), { ...opts, onFinish: () => confirmForm.reset() });
}
function newCodes() {
    recoveryForm.post(route('profile.two-factor.recovery-codes'), {
        ...opts,
        onSuccess: () => { askPassword.value = false; },
        onFinish: () => recoveryForm.reset(),
    });
}
function removeDevice(id) {
    router.delete(route('profile.two-factor.devices.destroy', id), opts);
}
function removeOthers() {
    router.delete(route('profile.two-factor.devices.destroy-others'), opts);
}
async function copyCodes() {
    await navigator.clipboard?.writeText(props.recoveryCodes.join('\n'));
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2000);
}
function printCodes() {
    window.print();
}
function when(iso) {
    return iso ? new Date(iso).toLocaleString(locale.value) : '-';
}

const linkClass = 'text-sm font-semibold text-primary-700 hover:underline dark:text-primary-300';
</script>

<template>
    <section data-help="two-factor-section" class="space-y-8">
        <header>
            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ t('two_factor.security.title') }}</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.security.hint') }}</p>
        </header>

        <!-- Method -->
        <div data-help="two-factor-method">
            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ t('two_factor.security.method_label') }}</p>
            <div class="mt-2 space-y-2">
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="radio" name="two_factor_method" :checked="twoFactor.channel === 'email'"
                        :disabled="!twoFactor.hasRealEmail" @change="setMethod('email')" />
                    {{ t('two_factor.security.method_email') }}
                </label>
                <p v-if="!twoFactor.hasRealEmail" class="ms-6 text-xs text-amber-700 dark:text-amber-300">{{ t('two_factor.security.email_unavailable') }}</p>
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="radio" name="two_factor_method" :checked="twoFactor.channel === 'app'"
                        :disabled="!twoFactor.appConfirmed" @change="setMethod('app')" />
                    {{ t('two_factor.security.method_app') }}
                </label>
            </div>

            <div class="mt-3">
                <button v-if="!twoFactor.setup" type="button" :class="linkClass" data-help="two-factor-app-setup" @click="startApp">
                    {{ twoFactor.appConfirmed ? t('two_factor.security.app_redo') : t('two_factor.security.app_setup') }}
                </button>
            </div>

            <div v-if="twoFactor.setup" class="mt-4 max-w-sm rounded-lg border border-slate-200 p-4 dark:border-slate-700">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.security.app_setup_intro') }}</p>
                <!-- Server-drawn SVG (bacon-qr-code), never user input. -->
                <div class="mt-3 flex justify-center rounded bg-white p-3" v-html="twoFactor.setup.qr" />
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ t('two_factor.security.manual_key') }}</p>
                <p dir="ltr" class="mt-1 select-all break-all rounded bg-slate-100 px-2 py-1 text-center font-mono text-sm dark:bg-slate-800 dark:text-slate-100">{{ twoFactor.setup.secret }}</p>
                <form class="mt-3" @submit.prevent="confirmApp">
                    <InputLabel for="two_factor_setup_code" :value="t('two_factor.security.code_label')" />
                    <TextInput id="two_factor_setup_code" v-model="confirmForm.code" class="mt-1 block w-full text-center tracking-widest"
                        inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" required />
                    <InputError class="mt-2" :message="confirmForm.errors.code" />
                    <div class="mt-3 flex items-center gap-4">
                        <PrimaryButton :disabled="confirmForm.processing">{{ t('two_factor.security.confirm') }}</PrimaryButton>
                        <button type="button" :class="linkClass" @click="cancelApp">{{ t('two_factor.security.cancel') }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Recovery codes -->
        <div data-help="two-factor-recovery">
            <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ t('two_factor.security.recovery_title') }}</h3>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.security.recovery_hint') }}</p>

            <div v-if="recoveryCodes?.length" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-4 dark:border-amber-500/40 dark:bg-amber-500/10">
                <p class="text-sm font-medium text-amber-800 dark:text-amber-200">{{ t('two_factor.security.recovery_save_now') }}</p>
                <ul dir="ltr" class="mt-3 grid grid-cols-1 gap-1 font-mono text-sm text-slate-900 sm:grid-cols-2 dark:text-slate-100">
                    <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                </ul>
                <div class="mt-3 flex gap-4">
                    <button type="button" :class="linkClass" @click="copyCodes">{{ copied ? t('two_factor.security.copied') : t('two_factor.security.copy') }}</button>
                    <button type="button" :class="linkClass" @click="printCodes">{{ t('two_factor.security.print') }}</button>
                </div>
            </div>

            <p v-else class="mt-2 text-sm" :class="twoFactor.recoveryLeft ? 'text-gray-600 dark:text-gray-300' : 'text-amber-700 dark:text-amber-300'">
                {{ twoFactor.recoveryLeft ? t('two_factor.security.recovery_left', { count: twoFactor.recoveryLeft }) : t('two_factor.security.recovery_none') }}
            </p>

            <div class="mt-3">
                <button v-if="!askPassword" type="button" :class="linkClass" @click="askPassword = true">{{ t('two_factor.security.recovery_new') }}</button>
                <form v-else class="max-w-sm" @submit.prevent="newCodes">
                    <InputLabel for="two_factor_password" :value="t('two_factor.security.password_label')" />
                    <PasswordInput id="two_factor_password" v-model="recoveryForm.password" class="mt-1 block w-full" autocomplete="current-password" />
                    <InputError class="mt-2" :message="recoveryForm.errors.password" />
                    <div class="mt-3 flex items-center gap-4">
                        <PrimaryButton :disabled="recoveryForm.processing">{{ t('two_factor.security.recovery_new') }}</PrimaryButton>
                        <button type="button" :class="linkClass" @click="askPassword = false">{{ t('two_factor.security.cancel') }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Trusted devices -->
        <div data-help="two-factor-devices">
            <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ t('two_factor.security.devices_title') }}</h3>
            <p v-if="!twoFactor.devices.length" class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ t('two_factor.security.devices_empty') }}</p>
            <div v-else class="mt-2 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-start text-xs uppercase text-slate-500 dark:text-slate-400">
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_device') }}</th>
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_ip') }}</th>
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_last_used') }}</th>
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_expires') }}</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="d in twoFactor.devices" :key="d.id" class="text-slate-700 dark:text-slate-200">
                            <td class="py-2 pe-4">
                                <span dir="ltr">{{ d.label }}</span>
                                <span v-if="d.current" class="ms-2 rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">{{ t('two_factor.security.device_this') }}</span>
                            </td>
                            <td class="py-2 pe-4" dir="ltr">{{ d.ip || '-' }}</td>
                            <td class="py-2 pe-4">{{ when(d.last_used_at) }}</td>
                            <td class="py-2 pe-4">{{ when(d.expires_at) }}</td>
                            <td class="py-2 text-end">
                                <button type="button" class="text-sm font-semibold text-rose-700 hover:underline dark:text-rose-300" @click="removeDevice(d.id)">{{ t('two_factor.security.device_remove') }}</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <button v-if="twoFactor.devices.some((d) => !d.current)" type="button" class="mt-3 text-sm font-semibold text-rose-700 hover:underline dark:text-rose-300" @click="removeOthers">
                {{ t('two_factor.security.devices_remove_others') }}
            </button>
        </div>
    </section>
</template>
```

- [ ] **Step 10: Mount it on the profile page**

In `resources/js/Pages/Profile/Edit.vue`:

1. Add `import TwoFactorSection from './Partials/TwoFactorSection.vue';` after the `UpdatePasswordForm` import.
2. Replace the `defineProps` block with:

```js
defineProps({
    status: {
        type: String,
    },
    twoFactor: { type: Object, default: null },
    recoveryCodes: { type: Array, default: null },
});
```

3. Right after the card holding `<UpdatePasswordForm class="max-w-xl" />`, add:

```vue
                <div
                    v-if="twoFactor"
                    class="bg-white dark:bg-slate-900 p-4 shadow sm:rounded-lg sm:p-8"
                >
                    <TwoFactorSection :two-factor="twoFactor" :recovery-codes="recoveryCodes" class="max-w-3xl" />
                </div>
```

- [ ] **Step 11: Run tests, i18n check, build**

Run: `php vendor/phpunit/phpunit/phpunit --filter "ProfileTwoFactorTest|PasswordUpdateTest|ProfileTest|PermissionMapTest|ActivityCoverageTest"`
Expected: all PASS.

Run: `npm run i18n:check && npm run build`
Expected: no missing keys; build succeeds.

- [ ] **Step 12: Commit**

```bash
git add app/Http/Middleware/EnsureTwoFactorEnabled.php bootstrap/app.php app/Services/TwoFactor/SecuritySummary.php app/Http/Controllers/Profile/TwoFactorController.php routes/web.php config/permissions.php app/Http/Controllers/ProfileController.php app/Http/Controllers/Auth/PasswordController.php resources/js/Pages/Profile/Partials/TwoFactorSection.vue resources/js/Pages/Profile/Edit.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/TwoFactor/ProfileTwoFactorTest.php
git commit -m "feat(2fa): profile security section (method, app, recovery codes, devices)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Admin "Reset 2FA"

**Files:**
- Modify: `app/Http/Controllers/UserController.php`, `routes/web.php` (users block, after `users.toggleActive` ~line 417), `app/Http/Middleware/HandleInertiaRequests.php` (`auth` array), `resources/js/Pages/Users/Index.vue`, `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/TwoFactor/AdminTwoFactorResetTest.php`

**Interfaces:**
- Consumes: `TrustedDeviceService::revokeOthers(User, null)`, middleware alias `two-factor`, activity route map entry `users.two-factor-reset` (Task 4).
- Produces: route `users.two-factor-reset` (POST `/users/{user}/two-factor-reset`, permission users/edit derived from the route name); shared prop `auth.twoFactor` (bool).

- [ ] **Step 1: Write the failing test**

`tests/Feature/TwoFactor/AdminTwoFactorResetTest.php`:

```php
<?php

namespace Tests\Feature\TwoFactor;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminTwoFactorResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
    }

    private function userWithTwoFactor(array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->forceFill([
            'two_factor_method' => 'app',
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['h1', 'h2'],
            'two_factor_confirmed_at' => now(),
        ])->save();
        $user->trustedDevices()->create(['token_hash' => hash('sha256', 't'), 'label' => 'x', 'expires_at' => now()->addDay()]);

        return $user;
    }

    #[Test]
    public function a_superadmin_resets_everything_and_it_is_recorded(): void
    {
        $admin = User::factory()->create(['privileges' => ['superadmin']]);
        $target = $this->userWithTwoFactor();

        $this->actingAs($admin)->post(route('users.two-factor-reset', $target))->assertSessionHas('success', 'flash.two_factor_reset');

        $fresh = $target->fresh();
        $this->assertNull($fresh->two_factor_method);
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertSame(0, $fresh->trustedDevices()->count());
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_RESET)->exists());
    }

    #[Test]
    public function a_user_without_the_edit_right_is_refused(): void
    {
        $plain = User::factory()->create();
        $target = $this->userWithTwoFactor();

        $this->actingAs($plain)->post(route('users.two-factor-reset', $target))->assertForbidden();
        $this->assertNotNull($target->fresh()->two_factor_secret);
    }

    #[Test]
    public function only_a_superadmin_resets_a_superadmin(): void
    {
        $editor = User::factory()->create(['privileges' => ['admin']]);
        $boss = $this->userWithTwoFactor(['privileges' => ['superadmin']]);

        $this->actingAs($editor)->post(route('users.two-factor-reset', $boss))->assertSessionHas('error', 'flash.two_factor_reset_forbidden');
        $this->assertNotNull($boss->fresh()->two_factor_secret);
    }

    #[Test]
    public function the_route_404s_while_the_switch_is_off(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $admin = User::factory()->create(['privileges' => ['superadmin']]);

        $this->actingAs($admin)->post(route('users.two-factor-reset', User::factory()->create()))->assertNotFound();
    }
}
```

Note: `privileges => ['admin']` is the legacy "full access" grant (`User::isAdmin()` covers admin+superadmin, see `app/Models/User.php` ~line 135). If that grant does not give `users/edit` in `effectivePermissions()`, give the editor a role with users/edit the same way `tests/Feature/UsersBatchTest.php` does, and keep the assertion.

- [ ] **Step 2: Run to verify failure**

Run: `php vendor/phpunit/phpunit/phpunit --filter AdminTwoFactorResetTest`
Expected: FAIL — `Route [users.two-factor-reset] not defined`.

- [ ] **Step 3: Controller action**

In `app/Http/Controllers/UserController.php` add `use App\Services\TwoFactor\TrustedDeviceService;` and, after `resetPassword()`:

```php
    /** Clear a user's two-step sign-in (lost phone): next sign-in starts again from the email code or app setup. */
    public function resetTwoFactor(Request $request, User $user, TrustedDeviceService $devices): RedirectResponse
    {
        if ($user->isSuperadmin() && ! $request->user()->isSuperadmin()) {
            return back()->with('error', 'flash.two_factor_reset_forbidden');
        }

        $user->forceFill([
            'two_factor_method' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $devices->revokeOthers($user, null);

        return back()->with('success', 'flash.two_factor_reset');
    }
```

- [ ] **Step 4: Route**

In `routes/web.php`, after the `users.toggleActive` route:

```php
        // Clear a user's two-step sign-in (users/edit, derived from the name; 404 while the switch is off).
        Route::post('/users/{user}/two-factor-reset', [UserController::class, 'resetTwoFactor'])
            ->middleware('two-factor')->name('users.two-factor-reset');
```

- [ ] **Step 5: Shared prop**

In `app/Http/Middleware/HandleInertiaRequests.php` add `use App\Services\TwoFactor\TwoFactorGate;` and inside the `'auth' => [...]` array, after `'canImpersonate' => ...,`:

```php
                // Two-step sign-in is on for this website (shows "Reset 2FA" on the users page).
                'twoFactor' => TwoFactorGate::enabled(),
```

- [ ] **Step 6: Users page button**

In `resources/js/Pages/Users/Index.vue`:

1. After `const canImpersonate = computed(...)` add:

```js
// Two-step sign-in reset (lost phone): users/edit, never yourself.
const twoFactorOn = computed(() => page.props.auth?.twoFactor ?? false);
const resetTwoFactorId = ref(null);

function resetTwoFactor() {
    router.post(route('users.two-factor-reset', resetTwoFactorId.value), {}, {
        preserveScroll: true,
        onFinish: () => { resetTwoFactorId.value = null; },
    });
}
```

2. Right after the reset-password `<IconButton ... icon="key" ... />` line add:

```vue
                                        <IconButton v-if="twoFactorOn && can('users', 'edit') && user.id !== currentUserId" icon="refresh" :label="t('two_factor.reset_action')" plain size="sm" :data-help="'users-2fa-reset-' + user.username" @click="resetTwoFactorId = user.id" />
```

3. After the existing `<ConfirmModal :show="!!deleteId" ... />` line add:

```vue
        <ConfirmModal :show="!!resetTwoFactorId" :message="t('two_factor.reset_confirm')" @confirm="resetTwoFactor" @cancel="resetTwoFactorId = null" />
```

- [ ] **Step 7: Client strings**

`en.json`:

```json
    "two_factor.reset_action": "Reset two-step sign-in",
    "two_factor.reset_confirm": "Reset this user's two-step sign-in? Their app link, recovery codes and trusted devices are removed. At the next sign-in they get an email code, or set up the app again.",
    "flash.two_factor_reset": "Two-step sign-in reset.",
    "flash.two_factor_reset_forbidden": "Only a super administrator can reset a super administrator."
```

`fr.json`:

```json
    "two_factor.reset_action": "Réinitialiser la connexion en deux étapes",
    "two_factor.reset_confirm": "Réinitialiser la connexion en deux étapes de cet utilisateur ? Son application liée, ses codes de secours et ses appareils approuvés sont supprimés. À la prochaine connexion, il recevra un code par e-mail ou configurera de nouveau l'application.",
    "flash.two_factor_reset": "Connexion en deux étapes réinitialisée.",
    "flash.two_factor_reset_forbidden": "Seul un super administrateur peut réinitialiser un super administrateur."
```

`ar.json`:

```json
    "two_factor.reset_action": "إعادة تعيين الدخول بخطوتين",
    "two_factor.reset_confirm": "إعادة تعيين الدخول بخطوتين لهذا المستخدم؟ يُحذف ربط التطبيق ورموز الاسترداد والأجهزة الموثوقة. في الدخول التالي يصله رمز بالبريد، أو يعيد إعداد التطبيق.",
    "flash.two_factor_reset": "تمت إعادة تعيين الدخول بخطوتين.",
    "flash.two_factor_reset_forbidden": "فقط المسؤول الأعلى يمكنه إعادة تعيين مسؤول أعلى."
```

- [ ] **Step 8: Run tests, i18n check, build**

Run: `php vendor/phpunit/phpunit/phpunit --filter "AdminTwoFactorResetTest|UsersBatchTest|PermissionMapTest"`
Expected: all PASS.

Run: `npm run i18n:check && npm run build`
Expected: clean.

- [ ] **Step 9: Commit**

```bash
git add app/Http/Controllers/UserController.php routes/web.php app/Http/Middleware/HandleInertiaRequests.php resources/js/Pages/Users/Index.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/TwoFactor/AdminTwoFactorResetTest.php
git commit -m "feat(2fa): admin reset for a lost phone

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Help article, deploy guide, full suite

**Files:**
- Create: `resources/help/ar/getting-started/two-step-sign-in.md`, `resources/help/fr/getting-started/two-step-sign-in.md`, `resources/help/en/getting-started/two-step-sign-in.md`
- Modify: `resources/help/topics.php`, `docs/deploy-hostinger.md`, `deploy/hostinger/env.example`

**Interfaces:**
- Consumes: UI labels from Tasks 4–6 (quote them exactly as in the i18n files).

- [ ] **Step 1: Register the article**

In `resources/help/topics.php`, change the `getting-started` articles list to:

```php
        'getting-started' => ['icon' => 'home', 'module' => null, 'articles' => ['login', 'two-step-sign-in', 'find-your-way', 'profile-password']],
```

- [ ] **Step 2: Arabic article**

`resources/help/ar/getting-started/two-step-sign-in.md`:

```markdown
---
title: كيف أدخل بخطوتين
summary: رمز يُطلب بعد كلمة المرور على كل جهاز جديد، بالبريد أو بتطبيق المصادقة.
pages: [profile.edit, two-factor.challenge]
keywords: [رمز, الدخول بخطوتين, تطبيق المصادقة, رموز الاسترداد, جهاز جديد, أمان]
related: [getting-started/login, getting-started/profile-password]
---

على جهاز جديد، يطلب الموقع رمزاً بعد كلمة المرور. بعدها يبقى الجهاز موثوقاً 30 يوماً.

:::example
في هذا الدليل، المستخدم **كريم** يدخل من هاتف جديد.
:::

:::step اكتب اسم المستخدم وكلمة المرور
اضغط «دخول» كالعادة. تظهر صفحة «الدخول بخطوتين».
:::

:::step افتح بريدك أو تطبيق المصادقة
بالبريد: تصلك رسالة فيها رمز من 6 أرقام. الرمز صالح 10 دقائق.
بالتطبيق: افتح التطبيق واقرأ رمز ASIREM.
:::

:::step اكتب الرمز واضغط «تأكيد»
تدخل إلى الموقع. يصلك بريد «دخول جديد إلى حسابك».
:::

:::step احفظ رموز الاسترداد
افتح صفحة «الملف الشخصي»، ثم قسم «الدخول بخطوتين». اضغط «إنشاء رموز جديدة». اطبعها واحفظها في مكان آمن.
:::

:::tip
لم يصل البريد؟ اضغط «إرسال رمز جديد» بعد دقيقة، أو «استعمل رمز استرداد».
:::

:::warning
ضاع هاتفك ولا رموز استرداد عندك؟ اطلب من مسؤول النادي «إعادة تعيين الدخول بخطوتين».
:::
```

- [ ] **Step 3: French article**

`resources/help/fr/getting-started/two-step-sign-in.md`:

```markdown
---
title: Comment me connecter en deux étapes
summary: Un code est demandé après le mot de passe sur chaque nouvel appareil, par e-mail ou par application.
pages: [profile.edit, two-factor.challenge]
keywords: [code, connexion en deux étapes, application d'authentification, codes de secours, nouvel appareil, sécurité]
related: [getting-started/login, getting-started/profile-password]
---

Sur un nouvel appareil, le site demande un code après le mot de passe. L'appareil reste ensuite approuvé 30 jours.

:::example
Dans ce guide, l'utilisateur **كريم** se connecte depuis un nouveau téléphone.
:::

:::step Saisissez votre nom d'utilisateur et votre mot de passe
Cliquez sur « Connexion » comme d'habitude. La page « Connexion en deux étapes » s'affiche.
:::

:::step Ouvrez votre e-mail ou votre application
Par e-mail : vous recevez un code à 6 chiffres, valable 10 minutes.
Par application : ouvrez l'application et lisez le code d'ASIREM.
:::

:::step Saisissez le code et cliquez sur « Confirmer »
Vous entrez dans le site. Vous recevez l'e-mail « Nouvelle connexion à votre compte ».
:::

:::step Gardez vos codes de secours
Ouvrez la page « Profil », section « Connexion en deux étapes ». Cliquez sur « Créer de nouveaux codes ». Imprimez-les et rangez-les en lieu sûr.
:::

:::tip
L'e-mail n'arrive pas ? Cliquez sur « Envoyer un nouveau code » après une minute, ou sur « Utiliser un code de secours ».
:::

:::warning
Téléphone perdu et plus de codes de secours ? Demandez au responsable du club de « Réinitialiser la connexion en deux étapes ».
:::
```

- [ ] **Step 4: English article**

`resources/help/en/getting-started/two-step-sign-in.md`:

```markdown
---
title: How do I sign in with two steps
summary: A code is asked after the password on every new device, by email or from an authenticator app.
pages: [profile.edit, two-factor.challenge]
keywords: [code, two-step sign-in, 2fa, authenticator app, recovery codes, new device, security]
related: [getting-started/login, getting-started/profile-password]
---

On a new device, the site asks for a code after your password. The device then stays trusted for 30 days.

:::example
In this guide, the user **كريم** signs in from a new phone.
:::

:::step Type your username and password
Click “Log in” as usual. The “Two-step sign-in” page appears.
:::

:::step Open your email or your authenticator app
By email: you get a 6-digit code, valid for 10 minutes.
By app: open the app and read the ASIREM code.
:::

:::step Type the code and click “Confirm”
You are in. You get an email “New sign-in to your account”.
:::

:::step Keep your recovery codes
Open the “Profile” page, section “Two-step sign-in”. Click “Make new codes”. Print them and keep them somewhere safe.
:::

:::tip
No email? Click “Send a new code” after a minute, or “Use a recovery code”.
:::

:::warning
Lost your phone and have no recovery codes? Ask the club administrator to “Reset two-step sign-in”.
:::
```

Before committing, open `resources/js/i18n/ar.json` and check that the button names quoted in «…» (`دخول`, `تأكيد`, `إرسال رمز جديد`, `استعمل رمز استرداد`, `إنشاء رموز جديدة`, `الملف الشخصي`, `إعادة تعيين الدخول بخطوتين`) match the app's labels exactly; fix the article text, not the app, if one differs (e.g. the login button label `log_in`). Do the same for fr/en.

- [ ] **Step 5: Help tests**

Run: `php vendor/phpunit/phpunit/phpunit --filter Help`
Expected: PASS (front-matter, twins and topic registry checks).

- [ ] **Step 6: Deploy guide**

In `deploy/hostinger/env.example`, replace the line `MAIL_MAILER=log` with:

```
# <- Email (needed for two-step sign-in codes). hPanel → Emails: create
# no-reply@asiremsport.com, then put its password below.
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_USERNAME=no-reply@asiremsport.com
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=no-reply@asiremsport.com
MAIL_FROM_NAME="${APP_NAME}"

# Two-step sign-in. Keep false until a test email has arrived (see the guide).
TWO_FACTOR_ENABLED=false
```

Append to `docs/deploy-hostinger.md`:

````markdown
## Email and two-step sign-in

Two-step sign-in sends codes by email, so the website must be able to send
mail first. Do these steps in order; never turn the switch on before step 3
works, or nobody (you included) can sign in from a new device.

1. **Create the mailbox.** hPanel → Emails → create `no-reply@asiremsport.com`
   with a strong password.
2. **Fill `.env`** on the server (File Manager or SSH):

   ```
   MAIL_MAILER=smtp
   MAIL_SCHEME=smtps
   MAIL_HOST=smtp.hostinger.com
   MAIL_PORT=465
   MAIL_USERNAME=no-reply@asiremsport.com
   MAIL_PASSWORD=the-mailbox-password
   MAIL_FROM_ADDRESS=no-reply@asiremsport.com
   TWO_FACTOR_ENABLED=false
   ```

   Then: `php artisan config:cache`
3. **Send a test email** (put your own address):

   ```
   php artisan tinker --execute="Mail::raw('ASIREM test', fn (\$m) => \$m->to('you@example.com')->subject('ASIREM test'));"
   ```

   Check the inbox and the spam folder. No mail = fix step 2 before going on.
4. **Give every user a real email** on the Users page. A user without one
   must link an authenticator app at their next sign-in.
5. **Turn it on:** set `TWO_FACTOR_ENABLED=true` in `.env`, then
   `php artisan config:cache`.

Locked out (lost phone, no recovery codes)? On the Users page, «إعادة تعيين
الدخول بخطوتين» clears that user's two-step sign-in. If the email itself
breaks for everyone, set `TWO_FACTOR_ENABLED=false` and `config:cache`.
````

- [ ] **Step 7: Migrate the dev DB check and full suite**

Run: `php artisan migrate --pretend` — expected: the two new migrations listed, nothing else unexpected.

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: whole suite green (previous count + the new tests). Fix any failure before committing.

Run: `npm run i18n:check && npm run build`
Expected: clean.

- [ ] **Step 8: Commit**

```bash
git add resources/help/topics.php resources/help/ar/getting-started/two-step-sign-in.md resources/help/fr/getting-started/two-step-sign-in.md resources/help/en/getting-started/two-step-sign-in.md docs/deploy-hostinger.md deploy/hostinger/env.example
git commit -m "docs(2fa): help article (ar/fr/en) and Hostinger email + switch guide

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

- [ ] **Step 9: Browser check (manual, switch on locally)**

In the worktree `.env` set `TWO_FACTOR_ENABLED=true` and `MAIL_MAILER=log`, run `php artisan migrate` on a copy of the dev DB, `php artisan serve --no-reload --port=2027`, then:

1. Sign in → `/two-factor` shows; the code is in `storage/logs/laravel.log`; typing it lands on the dashboard.
2. Sign out and in again → no code asked (trusted cookie).
3. Profile → Security: set up the app with a real phone, recovery codes shown once, device list shows "This device".
4. Arabic RTL and dark mode look right on the challenge page and the section; 320 px wide has no horizontal scroll.

Report what was checked. Do not merge to main or push: the owner decides (see `superpowers:finishing-a-development-branch`).
