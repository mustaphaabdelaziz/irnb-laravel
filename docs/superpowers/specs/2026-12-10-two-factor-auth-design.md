# Two-factor authentication (website) — design

Date: 2026-12-10 · Status: approved design, awaiting spec review

## Goal

When a user signs in to the ASIREM website from a browser it has not trusted
before, they must enter a one-time code after their password. The code comes by
email or from an authenticator app, as the user chooses. A trusted browser asks
again after 30 days.

## Owner decisions

| Question | Decision |
|---|---|
| Methods | Both. Email code is the default; the user may switch to an authenticator app. 8 one-time recovery codes. |
| Who | Everyone, every role. |
| Trust period | 30 days per browser. Users can list and remove trusted devices. |
| Scope | 2FA only. Other hardening points (headers, password length, per-username lock, upload types, impersonation guard, daily DB backup) are later batches. |
| Approach | Own small implementation with `pragmarx/google2fa` (TOTP) and `bacon/bacon-qr-code` (QR as inline SVG, no remote service). Not Fortify, not laragear/two-factor. |

## Out of scope

- Desktop app (NativePHP). It runs offline, so 2FA never applies when
  `config('nativephp-internal.running')` is true.
- SMS, WebAuthn/passkeys, "remember me" changes.
- Any other security hardening item (see Scope above).

## Constraints found in the code

- Production `.env` has `MAIL_MAILER=log`, so no email leaves the server today.
  Email codes need Hostinger SMTP first (mailbox such as
  `no-reply@asiremsport.com`, `smtp.hostinger.com`, port 465, `MAIL_SCHEME=smtps`).
- `users.email` is nullable; some accounts hold the placeholder
  `<username>@local.invalid`. Such an address counts as **no email**.
- Login lives in `LoginRequest::authenticate()` and
  `AuthenticatedSessionController::store()` (Breeze). `store()` records
  `USER_LOGGED_IN` and sets `logged_in_at`.
- Shared hosting: `QUEUE_CONNECTION=sync`, `CACHE_STORE=file`. Mail is sent
  inline during the request.
- No CDN or remote assets: the QR code is rendered server-side as SVG.

## Safety switch

`TWO_FACTOR_ENABLED` in `.env` → `config('auth.two_factor.enabled')`, default
`false`. When off, login behaves exactly as today and the profile Security
section is hidden. The owner turns it on only after a test email arrives, so a
broken SMTP setting cannot lock everyone out. `deploy/hostinger/env.example`
gets the line set to `false` plus the SMTP lines.

## Data

### `users` (new nullable columns)

| Column | Type | Notes |
|---|---|---|
| `two_factor_method` | string(10) null | `email` or `app`. Null = not chosen yet (treated as `email` when the user has a real email). |
| `two_factor_secret` | text null | TOTP secret, `encrypted` cast. Set only once the app is confirmed. |
| `two_factor_recovery_codes` | text null | `encrypted:array` cast of sha256 hashes of 8 codes (40 random bits each). |
| `two_factor_confirmed_at` | timestamp null | When the app was confirmed with a valid code. |

All four go in `$hidden`.

### `trusted_devices` (new table)

| Column | Type | Notes |
|---|---|---|
| `id` | id | |
| `user_id` | foreignId, cascade on delete | |
| `token_hash` | string(64), unique | `hash('sha256', $token)`; the raw token lives only in the cookie. |
| `label` | string(120) | Browser + OS parsed from the user agent (simple regex, no package), e.g. "Chrome · Windows". |
| `ip` | string(45) null | IP at creation. |
| `last_used_at` | timestamp null | Updated on each login through this device. |
| `expires_at` | timestamp | created + 30 days. |
| timestamps | | |

Expired rows are deleted lazily when the user logs in (no cron needed).

### Email codes

Kept in the cache, not the DB: key `2fa:email:{user_id}` →
`Hash::make($code)`, TTL 10 minutes. A new send replaces the old code. 6 digits
from `random_int`. Wrong tries are counted per user by the verify limiter below.

## Components

Each class has one job and is tested on its own.

| Unit | Job |
|---|---|
| `App\Services\TwoFactor\TwoFactorGate` | Decides after the password: `needsChallenge(User, Request): bool`. False when the switch is off, on desktop, during impersonation, or when the device cookie matches a live row for this user. |
| `App\Services\TwoFactor\TrustedDeviceService` | `trust(User, Request): Cookie`, `matches(User, Request): ?TrustedDevice`, `revokeAll(User, ?exceptId)`, `revoke(TrustedDevice)`. Cookie name `{SESSION_COOKIE}_device` (one per club), 30 days, `httponly`, `secure` per session config, `samesite=lax`, 40-char random token. |
| `App\Services\TwoFactor\EmailCodeService` | `send(User)`, `verify(User, string): bool`. Enforces 60 s resend cooldown and 5 sends/hour (RateLimiter key `2fa-send:{user_id}`). |
| `App\Services\TwoFactor\AuthenticatorService` | Wraps google2fa: `newSecret()`, `qrSvg(User, secret)`, `verify(secret, code)` with a window of 1 step (±30 s). Rejects reuse of the last accepted timestep (stored in cache `2fa:totp-last:{user_id}`). |
| `App\Services\TwoFactor\RecoveryCodeService` | `generate(User): array` (returns 8 plain codes `XXXXX-XXXXX` once, stores hashes), `consume(User, string): bool` (removes the used one). |
| `App\Http\Controllers\Auth\TwoFactorChallengeController` | `/two-factor` page: show, verify code, resend email, use recovery code, enroll app (users with no email). |
| `App\Http\Controllers\Profile\TwoFactorController` | Profile Security section: switch method, set up / confirm app, regenerate recovery codes (requires current password), list / revoke devices. |
| `App\Notifications\TwoFactorCodeNotification` | Mail with the 6-digit code, in the user's locale (ar/fr/en). |
| `App\Notifications\NewLoginNotification` | Mail "New sign-in to your account": device label, IP, time, and "if this wasn't you, change your password". Sent only when the user has a real email. |
| `User::hasRealEmail()` | True when email is filled and does not end with `@local.invalid`. |

## Login flow

1. `POST /login` → `LoginRequest::authenticate()` unchanged (password check,
   5-try lock, disabled-account check). It ends with the user logged in.
2. `AuthenticatedSessionController::store()` asks `TwoFactorGate`.
   - **No challenge:** current behaviour (regenerate session, `logged_in_at`,
     `USER_LOGGED_IN`, redirect intended). If a device matched, bump its
     `last_used_at`.
   - **Challenge:** log out the guard, regenerate the session, store
     `2fa.user_id`, `2fa.remember`, `2fa.started_at` in the session, redirect to
     `route('two-factor.challenge')`. Nothing else is recorded yet.
3. `GET /two-factor` (guest middleware; redirects to `/login` when there is no `2fa.user_id` or it is
   older than 10 minutes). Which screen:
   - Method `app` and confirmed → enter app code.
   - Else user has a real email → a code is sent on first display; enter email
     code; "Resend" button (shows the cooldown).
   - Else (no real email, no confirmed app) → **enroll screen**: QR + manual
     key + code field. Confirming saves the secret, sets method `app`, shows
     the recovery codes once, then continues to step 4.
   - Always: "Use a recovery code" link. When the user has both an email and a
     confirmed app, "Send a code by email instead" link too.
4. `POST /two-factor` with a correct code (or recovery code):
   `Auth::login($user, remember)`, regenerate session, clear `2fa.*`,
   `trust()` → queue device cookie, delete expired devices, set
   `logged_in_at`, record `USER_LOGGED_IN` and new
   `TWO_FACTOR_DEVICE_TRUSTED`, send `NewLoginNotification`, redirect intended.
   A used recovery code also records `TWO_FACTOR_RECOVERY_USED`.
5. Wrong code: validation error. 5 wrong codes for this pending login
   (RateLimiter key `2fa-verify:{user_id}`, per user so changing IP does not help) → clear `2fa.*`, back to
   `/login` with "Too many attempts, sign in again".

Routes (in `routes/auth.php`, `guest` + `throttle:20,1`):
`GET two-factor`, `POST two-factor`, `POST two-factor/resend`,
`POST two-factor/enroll`.

## Profile → Security section

New partial `resources/js/Pages/Profile/Partials/TwoFactorSection.vue`, shown
when the switch is on.

- **Method:** radio Email / Authenticator app. Email disabled (with a hint)
  when the user has no real email.
- **Set up app:** QR (inline SVG) + manual key + code field. Secret is kept in
  the session (`two_factor_setup_secret`) until confirmed; only then written to the user. Re-setting up
  replaces the old secret.
- **Recovery codes:** "Show new codes" asks for the current password, then
  shows 8 codes once with Copy and Print. Generated automatically the first time
  the app is confirmed.
- **Trusted devices:** table of label, IP, last used, expires; "Remove" per row;
  "Remove all other devices". The current device is marked.
- **Password change** (`PasswordController@update`) revokes all trusted devices
  except the current one.

## Admin

Users page (user show page, guarded by the same permission as editing a user):
**"Reset 2FA"** button with confirm. Clears method, secret, recovery codes,
confirmed_at and all trusted devices; records `TWO_FACTOR_RESET`. The user then
gets the email code (or the enroll screen) at next login.

## Impersonation

"Log in as" does not trigger 2FA for the target (the actor already passed it).
Leaving impersonation returns to the actor's session unchanged. The impersonation
guard itself is a later batch.

## Activity log

New `ActivityAction` cases: `TWO_FACTOR_DEVICE_TRUSTED`,
`TWO_FACTOR_RECOVERY_USED`, `TWO_FACTOR_METHOD_CHANGED`, `TWO_FACTOR_RESET`,
`TWO_FACTOR_DEVICE_REVOKED`. Labels in ar/fr/en like the existing ones.

## Errors and edge cases

| Case | Behaviour |
|---|---|
| Mail send throws (SMTP down) | Catch, log at `error`, show "Email could not be sent" with links to the app / recovery code. Never reveal SMTP details. |
| Cookie present but row expired, revoked, or belongs to another user | Treated as no cookie; challenge. |
| User disabled between password and code | Verify step re-checks `is_active`; refuse like login does. |
| Pending login older than 10 minutes | Back to `/login`. |
| Same TOTP code replayed | Refused (last timestep check). |
| Switch turned off later | Existing secrets and devices stay in the DB, unused; turning it back on resumes. |
| Recovery codes all used | Section warns "0 codes left — generate new ones". |

## Translations and help

- All strings in `resources/js/i18n/{ar,fr,en}.json` (flat dotted keys; no key
  segment named after a String method; `npm run i18n:check`) and the mail
  templates in `lang/{ar,fr,en}`.
- Help Center: one new article "Two-step sign-in" in `resources/help/ar`, `fr`,
  `en`, registered in `resources/help/topics.php`.
- `docs/deploy-hostinger.md`: new section "Email and two-step sign-in": create
  the mailbox in hPanel, the SMTP `.env` lines, send a test mail
  (`php artisan tinker` one-liner), then set `TWO_FACTOR_ENABLED=true` and
  `php artisan config:cache`.

## Rollout order (owner)

1. Deploy code with `TWO_FACTOR_ENABLED=false`, run `php artisan migrate`.
2. Set SMTP in `.env`, `config:cache`, send a test email.
3. Add real emails for every user who should get email codes (others will
   enroll an app at their next login).
4. Set `TWO_FACTOR_ENABLED=true`, `config:cache`.

## Known risk

A user with no real email and no confirmed app is enrolled with the password
alone on their first challenged login. Someone who already has that password
could link their own phone first. Mitigation: step 3 of the rollout. Admin
"Reset 2FA" undoes a wrong enrollment.

## Testing

Feature tests (PHPUnit, as the suite uses today), `Notification::fake()`,
TOTP codes generated with google2fa inside the tests:

- Switch off → login unchanged; switch on → challenge.
- Desktop (`nativephp-internal.running` true) → no challenge.
- Valid device cookie → no challenge; expired / other user's / revoked → challenge.
- Email code: sent on first display, right code logs in, wrong code ×5 → back to
  login, expired after 10 min, resend cooldown and hourly cap.
- App code: right code logs in, replay refused, ±1 step accepted.
- Recovery code: works once, then refused; activity recorded.
- No-email user: enroll screen, confirm saves secret and shows recovery codes.
- Remember-me flag survives the challenge.
- Disabled user between steps refused.
- Profile: switch method, app setup confirm, regenerate codes needs password,
  revoke device, password change revokes others.
- Admin reset clears everything and is permission-gated.
- Impersonation skips the challenge.
- New-login mail sent only for real emails.

Unit tests for `TrustedDeviceService`, `EmailCodeService`,
`RecoveryCodeService`, `User::hasRealEmail()`, user-agent label parsing.
