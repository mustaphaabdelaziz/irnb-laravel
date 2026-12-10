# Install Link + Installable Web App Implementation Plan (Plan B — spec phase 2)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** From the online (Hostinger) site, staff open one shareable link (`/install`) and install the club's app on a phone home screen or a computer (Chrome/Edge), opening full-screen with the club's name and icon.

**Architecture:** Laravel serves a per-club web manifest and PNG icons generated with GD from the club logo (cached on the public disk). A static service worker caches only hashed build assets and shows an offline page; it never caches club data. A public Inertia page `Public/Install` explains installation per device, offers the browser's install prompt and a QR code (server-side SVG via `mpdf/qrcode`). Everything is off in the desktop (NativePHP) app.

**Tech Stack:** Laravel 13, Inertia + Vue 3, GD, `mpdf/qrcode` (already in composer.json), PHPUnit feature tests, Playwright for the browser check.

Spec: `docs/superpowers/specs/2026-12-10-mobile-layout-and-install-design.md` (phase 2). Plan A (`2026-12-10-phone-layout.md`) should be merged first (standalone mode relies on its tab bar's safe-area padding), but nothing here depends on its code.

## Global Constraints

- Web only: every route returns **404** and nothing registers when `config('nativephp-internal.running')` is true (the Inertia shared prop `isDesktop`).
- No CDN / remote resources; QR generated on the server, no remote QR service.
- Service worker: `/build/assets/*` cache-first; pages, Inertia requests, API, `/media` **never cached**; offline navigation shows `/offline.html`.
- HTTPS required for install (live site has it); `127.0.0.1` counts as secure for local testing.
- New i18n keys in **ar, fr and en** via `node scripts/i18n-add.mjs`; `npm run i18n:check`.
- Help Center: an Arabic article needs its fr and en twins.
- Git: worktree; stage explicit files. `main`'s working tree holds the owner's **uncommitted** `Settings/General.vue`, `WebsiteConfig.php` and `i18n/*.json` — Task 5 touches `General.vue`: ask the owner to commit their work first (or skip that one step and leave the user-menu entry as the only in-app entry).
- No parallel test runs; whole suite `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.

## File Structure

| File | Responsibility |
|---|---|
| `app/Support/PwaIcons.php` (new) | square PNG icons from the club logo (fallback ASIREM mark), cached |
| `app/Http/Controllers/PwaController.php` (new) | `manifest`, `icon`, `install` actions |
| `routes/web.php` | 3 public routes near `Route::get('/', …)` |
| `resources/views/app.blade.php` | `<link rel="manifest">` + icon on web only |
| `public/sw.js` (new) | service worker |
| `public/offline.html` (new) | self-contained offline page |
| `resources/js/lib/installPlatform.js` (new) | pure: detect android / ios / desktop from UA |
| `tests/js/installPlatform.test.mjs` (new) | node tests |
| `resources/js/Composables/useInstallPrompt.js` (new) | captures `beforeinstallprompt`, installed state, platform |
| `resources/js/app.js` | registers the SW (web only), imports the composable early |
| `resources/js/Pages/Public/Install.vue` (new) | the install page |
| `resources/js/Components/InstallLinkCard.vue` (new) | link + copy + QR for Settings |
| `resources/js/Layouts/AppShell.vue` | "Install app" in the user menu |
| `resources/help/{ar,fr,en}/getting-started/install-app.md` (new), `resources/help/topics.php` | help article |
| `tests/Feature/PwaTest.php` (new) | manifest, icons, install page, desktop 404, blade link |

---

### Task 1: Club icons — `PwaIcons` + icon route

**Files:**
- Create: `app/Support/PwaIcons.php`
- Create: `app/Http/Controllers/PwaController.php` (icon action only for now)
- Modify: `routes/web.php` (after `Route::get('/', [PublicController::class, 'home'])->name('home');`, line 114)
- Test: `tests/Feature/PwaTest.php`

**Interfaces:**
- Produces: `PwaIcons::path(int $size, bool $maskable = false): string` (absolute path of a PNG); routes `GET /pwa/icon-192.png`, `/pwa/icon-512.png`, `/pwa/icon-512-maskable.png` named `pwa.icon`.

- [ ] **Step 1: Write the failing tests** — `tests/Feature/PwaTest.php`

```php
<?php

namespace Tests\Feature;

use App\Models\WebsiteConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PwaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function giveClubLogo(): void
    {
        Storage::disk('public')->putFileAs('logos', UploadedFile::fake()->image('club.png', 300, 200), 'club.png');
        WebsiteConfig::singleton()->update(['branding' => ['logo' => '/media/logos/club.png']]);
    }

    private function pngSize(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);

        return [$info[0], $info[1], $info['mime']];
    }

    #[Test]
    public function icons_are_square_pngs_made_from_the_club_logo(): void
    {
        $this->giveClubLogo();

        foreach (['192' => 192, '512' => 512, '512-maskable' => 512] as $variant => $size) {
            $response = $this->get("/pwa/icon-{$variant}.png")->assertOk();
            $this->assertSame([$size, $size, 'image/png'], $this->pngSize(file_get_contents($response->baseResponse->getFile()->getPathname())));
        }
    }

    #[Test]
    public function without_a_logo_the_product_mark_is_used(): void
    {
        $response = $this->get('/pwa/icon-192.png')->assertOk();
        $this->assertSame([192, 192, 'image/png'], $this->pngSize(file_get_contents($response->baseResponse->getFile()->getPathname())));
    }

    #[Test]
    public function an_icon_is_generated_once_per_logo_and_size(): void
    {
        $this->giveClubLogo();
        $this->get('/pwa/icon-192.png')->assertOk();
        $this->get('/pwa/icon-192.png')->assertOk();

        $this->assertCount(1, Storage::disk('public')->files('pwa'));
    }

    #[Test]
    public function other_sizes_are_not_served(): void
    {
        $this->get('/pwa/icon-64.png')->assertNotFound();
    }

    #[Test]
    public function the_desktop_app_serves_no_icons(): void
    {
        config(['nativephp-internal.running' => true]);
        $this->get('/pwa/icon-192.png')->assertNotFound();
    }
}
```

- [ ] **Step 2: Run — expect FAIL**

Run: `php artisan test --filter=PwaTest`
Expected: FAIL (404 on `/pwa/icon-192.png` for the first three tests).

- [ ] **Step 3: Implement `app/Support/PwaIcons.php`**

```php
<?php

namespace App\Support;

use App\Models\WebsiteConfig;
use Illuminate\Support\Facades\Storage;

/**
 * Square PNG app icons for the installable web app, made from the club logo
 * (or the ASIREM mark when there is none or GD cannot read it). Generated once
 * per logo file, size and variant, then served from the public disk.
 */
final class PwaIcons
{
    private const FALLBACK = 'brand/asirem-mark-light.png';

    public static function path(int $size, bool $maskable = false): string
    {
        $source = self::sourcePath();
        $key = md5($source.'|'.@filemtime($source).'|'.$size.'|'.($maskable ? 'maskable' : 'any'));
        $relative = "pwa/icon-{$key}.png";
        $disk = Storage::disk('public');

        if (! $disk->exists($relative)) {
            $disk->put($relative, self::render($source, $size, $maskable));
        }

        return $disk->path($relative);
    }

    private static function sourcePath(): string
    {
        $logo = WebsiteConfig::singleton()->branding['logo'] ?? null;

        if (is_string($logo) && str_starts_with($logo, '/media/')) {
            $relative = rawurldecode(substr($logo, strlen('/media/')));
            $disk = Storage::disk('public');
            if ($disk->exists($relative) && @getimagesize($disk->path($relative)) !== false) {
                return $disk->path($relative);
            }
        }

        return public_path(self::FALLBACK);
    }

    private static function render(string $source, int $size, bool $maskable): string
    {
        $logo = @imagecreatefromstring((string) file_get_contents($source))
            ?: imagecreatefromstring((string) file_get_contents(public_path(self::FALLBACK)));

        $canvas = imagecreatetruecolor($size, $size);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));

        // A maskable icon may be cropped to a circle: keep the logo inside the
        // central safe zone. A plain icon gets a small margin.
        $box = (int) round($size * ($maskable ? 0.6 : 0.84));
        $width = imagesx($logo);
        $height = imagesy($logo);
        $scale = min($box / $width, $box / $height);
        $drawWidth = max(1, (int) round($width * $scale));
        $drawHeight = max(1, (int) round($height * $scale));
        imagecopyresampled($canvas, $logo, intdiv($size - $drawWidth, 2), intdiv($size - $drawHeight, 2), 0, 0, $drawWidth, $drawHeight, $width, $height);

        ob_start();
        imagepng($canvas);
        $png = (string) ob_get_clean();
        imagedestroy($logo);
        imagedestroy($canvas);

        return $png;
    }
}
```

- [ ] **Step 4: Implement the controller (icon) and route**

`app/Http/Controllers/PwaController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Support\PwaIcons;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The installable web app: manifest, icons and the install page. Web only. */
class PwaController extends Controller
{
    public function icon(string $variant): BinaryFileResponse
    {
        abort_if((bool) config('nativephp-internal.running'), 404);

        return response()->file(PwaIcons::path((int) $variant, str_ends_with($variant, 'maskable')), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
```

`routes/web.php`, after the `home` route (add `use App\Http\Controllers\PwaController;` with the other imports, alphabetically):

```php
// Installable web app (phones and computers). Off in the desktop app.
Route::get('/pwa/icon-{variant}.png', [PwaController::class, 'icon'])
    ->where('variant', '192|512|512-maskable')->name('pwa.icon')->withoutMiddleware('web');
```

- [ ] **Step 5: Run — expect PASS**

Run: `php artisan test --filter=PwaTest`
Expected: 5 passed.

- [ ] **Step 6: Commit**

```bash
git add app/Support/PwaIcons.php app/Http/Controllers/PwaController.php routes/web.php tests/Feature/PwaTest.php
git commit -m "feat(pwa): club app icons generated from the logo"
```

---

### Task 2: Web manifest + blade link

**Files:**
- Modify: `app/Http/Controllers/PwaController.php` (add `manifest`)
- Modify: `routes/web.php` (next to the icon route)
- Modify: `resources/views/app.blade.php:28-34`
- Test: `tests/Feature/PwaTest.php` (add tests)

**Interfaces:**
- Consumes: `ClubIdentity::name()`, `ClubIdentity::shortName()`, `Theme::themeColor()` (exist), `pwa.icon` route (Task 1).
- Produces: `GET /manifest.webmanifest` named `pwa.manifest`.

- [ ] **Step 1: Add failing tests** to `PwaTest`

```php
    #[Test]
    public function the_manifest_names_the_club_and_opens_standalone(): void
    {
        WebsiteConfig::singleton()->update(['club_short_name' => 'IRNB', 'club_name' => ['ar' => 'اتحاد رياضي', 'fr' => 'Union sportive']]);

        $response = $this->get('/manifest.webmanifest')->assertOk();

        $this->assertStringContainsString('application/manifest+json', $response->headers->get('Content-Type'));
        $response->assertJson([
            'short_name' => 'IRNB',
            'display' => 'standalone',
            'start_url' => '/dashboard',
            'scope' => '/',
        ]);
        $this->assertContains($response->json('name'), ['اتحاد رياضي', 'Union sportive']);
        $this->assertSame(['192x192', '512x512', '512x512'], array_column($response->json('icons'), 'sizes'));
        $this->assertSame('maskable', $response->json('icons.2.purpose'));
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $response->json('theme_color'));
    }

    #[Test]
    public function pages_link_the_manifest_on_the_web_only(): void
    {
        $this->get('/login')->assertOk()->assertSee('rel="manifest"', false);

        config(['nativephp-internal.running' => true]);
        $this->get('/login')->assertOk()->assertDontSee('rel="manifest"', false);
        $this->get('/manifest.webmanifest')->assertNotFound();
    }
```

- [ ] **Step 2: Run — expect FAIL**

Run: `php artisan test --filter=PwaTest`
Expected: the two new tests FAIL (404 / no `rel="manifest"`).

- [ ] **Step 3: Implement**

In `PwaController` add imports `use App\Models\WebsiteConfig; use App\Support\ClubIdentity; use App\Support\Theme; use Illuminate\Http\JsonResponse;` and:

```php
    public function manifest(): JsonResponse
    {
        abort_if((bool) config('nativephp-internal.running'), 404);

        $config = WebsiteConfig::singleton();
        $locale = app()->getLocale();
        $names = ClubIdentity::name($config);
        $shortName = ClubIdentity::shortName($config);

        return response()->json([
            'name' => $names[$locale] ?? (reset($names) ?: $shortName),
            'short_name' => $shortName,
            'lang' => $locale,
            'dir' => $locale === 'ar' ? 'rtl' : 'ltr',
            'start_url' => '/dashboard',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => Theme::themeColor($config->branding ?? []),
            'icons' => [
                ['src' => route('pwa.icon', '192', false), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => route('pwa.icon', '512', false), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => route('pwa.icon', '512-maskable', false), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
```

Route (keeps the `web` group, so the guest's language applies):

```php
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
```

`resources/views/app.blade.php`: in the `@php` block add `$isDesktop = (bool) config('nativephp-internal.running');`. After `<meta name="theme-color" …>` add:

```blade
        @unless ($isDesktop)
            {{-- Installable web app: manifest + home-screen icon (phones, Chrome/Edge on computers). --}}
            <link rel="manifest" href="{{ route('pwa.manifest', [], false) }}">
            <meta name="mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-title" content="{{ $appTitle }}">
        @endunless
```

and change the apple-touch-icon line to `<link rel="apple-touch-icon" href="{{ $isDesktop ? $iconUrl : route('pwa.icon', '192', false) }}">`.

- [ ] **Step 4: Run — expect PASS**

Run: `php artisan test --filter=PwaTest`
Expected: 7 passed.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/PwaController.php routes/web.php resources/views/app.blade.php tests/Feature/PwaTest.php
git commit -m "feat(pwa): per-club web manifest, linked on the web only"
```

---

### Task 3: Service worker, offline page, registration, install-prompt composable

**Files:**
- Create: `public/sw.js`
- Create: `public/offline.html`
- Create: `resources/js/lib/installPlatform.js`
- Create: `tests/js/installPlatform.test.mjs`
- Create: `resources/js/Composables/useInstallPrompt.js`
- Modify: `resources/js/app.js` (imports; inside `setup()` before `return app.mount(el);`)

**Interfaces:**
- Produces: `installPlatform(userAgent: string, maxTouchPoints: number) → 'android' | 'ios' | 'desktop'`.
- Produces: `useInstallPrompt() → { canPrompt: Ref<boolean>, installed: Ref<boolean>, platform: 'android'|'ios'|'desktop', promptInstall(): Promise<'accepted'|'dismissed'|'unavailable'> }`.

- [ ] **Step 1: Failing test** — `tests/js/installPlatform.test.mjs`

```js
import test from 'node:test';
import assert from 'node:assert/strict';
import { installPlatform } from '../../resources/js/lib/installPlatform.js';

test('Android phones and tablets', () => {
    assert.equal(installPlatform('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36', 5), 'android');
});

test('iPhone, and iPad that reports itself as a Mac', () => {
    assert.equal(installPlatform('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1', 5), 'ios');
    assert.equal(installPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', 5), 'ios');
});

test('Windows and a real Mac are desktop', () => {
    assert.equal(installPlatform('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36', 0), 'desktop');
    assert.equal(installPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131 Safari/537.36', 0), 'desktop');
});
```

- [ ] **Step 2: Run — expect FAIL**

Run: `node --test tests/js/installPlatform.test.mjs` — FAIL, module not found.

- [ ] **Step 3: Implement `resources/js/lib/installPlatform.js`**

```js
// Which install steps to show first. Pure, for node --test.
// iPadOS Safari reports "Macintosh" — a Mac with a touch screen is an iPad.
export function installPlatform(userAgent, maxTouchPoints = 0) {
    const ua = String(userAgent ?? '');
    if (/Android/i.test(ua)) return 'android';
    if (/iPhone|iPad|iPod/i.test(ua) || (/Macintosh/i.test(ua) && maxTouchPoints > 1)) return 'ios';
    return 'desktop';
}
```

Run the test again — expect `# pass 3`.

- [ ] **Step 4: `resources/js/Composables/useInstallPrompt.js`**

```js
import { computed, readonly, ref } from 'vue';
import { installPlatform } from '@/lib/installPlatform';

const deferred = ref(null);
const installed = ref(false);

if (typeof window !== 'undefined') {
    const standalone = window.matchMedia?.('(display-mode: standalone)');
    installed.value = Boolean(standalone?.matches || window.navigator.standalone);
    standalone?.addEventListener?.('change', (e) => { installed.value = e.matches; });
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferred.value = event;
    });
    window.addEventListener('appinstalled', () => {
        installed.value = true;
        deferred.value = null;
    });
}

const platform = typeof navigator !== 'undefined' ? installPlatform(navigator.userAgent, navigator.maxTouchPoints) : 'desktop';
const canPrompt = computed(() => deferred.value !== null);

export function useInstallPrompt() {
    async function promptInstall() {
        if (!deferred.value) return 'unavailable';
        deferred.value.prompt();
        const { outcome } = await deferred.value.userChoice;
        deferred.value = null;
        return outcome;
    }
    return { canPrompt, installed: readonly(installed), platform, promptInstall };
}
```


- [ ] **Step 5: `public/sw.js`**

```js
// ASIREM web app service worker. Caches only the hashed build files (they never
// change under the same name) and an offline page. Club data — pages, Inertia
// requests, API, /media — always comes from the server and is never stored, so
// a shared phone keeps nothing.
const CACHE = 'asirem-v1';
const OFFLINE = '/offline.html';
const MAX_ASSETS = 300;

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.add(OFFLINE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

async function trim(cache) {
    const keys = await cache.keys();
    const assets = keys.filter((request) => new URL(request.url).pathname.startsWith('/build/assets/'));
    await Promise.all(assets.slice(0, Math.max(0, assets.length - MAX_ASSETS)).map((request) => cache.delete(request)));
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (url.pathname.startsWith('/build/assets/')) {
        event.respondWith(caches.open(CACHE).then(async (cache) => {
            const hit = await cache.match(request);
            if (hit) return hit;
            const response = await fetch(request);
            if (response.ok) {
                await cache.put(request, response.clone());
                trim(cache);
            }
            return response;
        }));
        return;
    }

    // A full page load (not an Inertia XHR): network, offline page on failure.
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));
    }
});
```

- [ ] **Step 6: `public/offline.html`** (self-contained, no external files)

```html
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>لا يوجد اتصال · Hors ligne · Offline</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font-family: system-ui, sans-serif; background: #f8fafc; color: #0f172a; }
        main { max-width: 22rem; padding: 2rem; text-align: center; }
        p { margin: .4rem 0; color: #475569; }
        p[dir=ltr] { font-size: .95rem; }
        button { margin-top: 1.25rem; min-height: 44px; padding: 0 1.5rem; border: 0; border-radius: .75rem; background: #0f3d7a; color: #fff; font-size: 1rem; font-weight: 600; }
        @media (prefers-color-scheme: dark) { body { background: #020617; color: #f1f5f9; } p { color: #94a3b8; } }
    </style>
</head>
<body>
    <main>
        <h1>لا يوجد اتصال بالإنترنت</h1>
        <p>تحقق من الاتصال ثم أعد المحاولة.</p>
        <p dir="ltr">Pas de connexion — vérifiez le réseau puis réessayez.</p>
        <p dir="ltr">No connection — check your network and try again.</p>
        <button type="button" onclick="location.reload()">إعادة المحاولة · Réessayer · Retry</button>
    </main>
</body>
</html>
```

- [ ] **Step 7: Register in `resources/js/app.js`**

Add near the other imports: `import '@/Composables/useInstallPrompt';` (side effect: starts listening for `beforeinstallprompt` immediately).

Inside `setup({ el, App, props, plugin })`, just before `return app.mount(el);`:

```js
        // Installable web app: the service worker caches build files only.
        // Never in the desktop app (it is not a browser and works offline already).
        if (!props.initialPage.props.isDesktop && 'serviceWorker' in navigator && window.isSecureContext) {
            window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
        }
```

- [ ] **Step 8: Build and check in a browser**

Run: `npm run build && npm run test:js` (all pass). Start the probe server (Plan A, Task 9 Step 1). Playwright at 1440 px, logged in: after load + reload, `await page.evaluate(() => navigator.serviceWorker.controller !== null)` is `true`; `await page.evaluate(() => caches.keys())` contains `asirem-v1`; then `ctx.setOffline(true)` and `page.goto(base + '/dashboard')` shows "لا يوجد اتصال". Then `ctx.setOffline(false)` and load an Inertia page: Network shows `/dashboard` fetched from the server (not `(ServiceWorker)` cache). The desktop path is covered by reading the guard: registration depends on the same `isDesktop` prop the Task 2 test exercises.

- [ ] **Step 9: Commit**

```bash
git add public/sw.js public/offline.html resources/js/lib/installPlatform.js tests/js/installPlatform.test.mjs resources/js/Composables/useInstallPrompt.js resources/js/app.js
git commit -m "feat(pwa): service worker for build files, offline page, install prompt"
```

---

### Task 4: The install link — `/install` page with QR

**Files:**
- Modify: `app/Http/Controllers/PwaController.php` (add `install`)
- Modify: `routes/web.php`
- Create: `resources/js/Pages/Public/Install.vue`
- Modify: i18n catalogs via `scripts/i18n-add.mjs`
- Test: `tests/Feature/PwaTest.php`

**Interfaces:**
- Consumes: `useInstallPrompt()` (Task 3), `GuestLayout`.
- Produces: `GET /install` named `install`; Inertia page `Public/Install` with props `installUrl: string`, `qrSvg: string`; i18n keys `install.*` (also used by Task 5).

- [ ] **Step 1: Failing tests** in `PwaTest`

```php
    #[Test]
    public function the_install_page_opens_without_signing_in_and_carries_a_qr_code(): void
    {
        $this->get('/install')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Install')
                ->where('installUrl', route('install'))
                ->where('qrSvg', fn ($svg) => str_starts_with($svg, '<svg') && str_contains($svg, '<rect')));
    }

    #[Test]
    public function the_desktop_app_has_no_install_page(): void
    {
        config(['nativephp-internal.running' => true]);
        $this->get('/install')->assertNotFound();
    }
```

Run: `php artisan test --filter=PwaTest` — the two new tests FAIL (404). (If `assertInertia` is unavailable, the project's other tests show the helper in use: `grep -rn "assertInertia" tests/Feature | head -1`.)

- [ ] **Step 2: Controller + route**

Add imports `use Inertia\Inertia; use Inertia\Response; use Mpdf\QrCode\Output\Svg; use Mpdf\QrCode\QrCode;` and:

```php
    public function install(): Response
    {
        abort_if((bool) config('nativephp-internal.running'), 404);

        $url = route('install');
        $svg = (new Svg())->output(new QrCode($url, 'M'), 220);

        return Inertia::render('Public/Install', [
            'installUrl' => $url,
            // Inline SVG made here from our own URL: no remote QR service.
            'qrSvg' => trim((string) preg_replace('/^<\?xml[^>]*>\s*/', '', $svg)),
        ]);
    }
```

Route: `Route::get('/install', [PwaController::class, 'install'])->name('install');`

- [ ] **Step 3: i18n keys**

Scratch `install-keys.json`:

```json
{
    "install.title": { "ar": "ثبّت التطبيق", "fr": "Installer l'application", "en": "Install the app" },
    "install.lead": { "ar": "افتح التطبيق من أيقونة على الهاتف أو الحاسوب، بدون شريط عنوان.", "fr": "Ouvrez l'application depuis une icône sur le téléphone ou l'ordinateur, sans barre d'adresse.", "en": "Open the app from an icon on your phone or computer, with no address bar." },
    "install.button": { "ar": "تثبيت التطبيق", "fr": "Installer", "en": "Install app" },
    "install.installed": { "ar": "التطبيق مثبّت على هذا الجهاز.", "fr": "L'application est installée sur cet appareil.", "en": "The app is installed on this device." },
    "install.open_app": { "ar": "فتح التطبيق", "fr": "Ouvrir l'application", "en": "Open the app" },
    "install.android": { "ar": "هاتف أندرويد", "fr": "Téléphone Android", "en": "Android phone" },
    "install.android_steps": { "ar": "في Chrome أو Brave: اضغط ⋮ ثم «تثبيت التطبيق» أو «إضافة إلى الشاشة الرئيسية».", "fr": "Dans Chrome ou Brave : touchez ⋮ puis « Installer l'application » ou « Ajouter à l'écran d'accueil ».", "en": "In Chrome or Brave: tap ⋮ then “Install app” or “Add to Home screen”." },
    "install.ios": { "ar": "آيفون أو آيباد", "fr": "iPhone ou iPad", "en": "iPhone or iPad" },
    "install.ios_steps": { "ar": "في Safari: اضغط زر المشاركة ⬆ ثم «إضافة إلى الشاشة الرئيسية».", "fr": "Dans Safari : touchez Partager ⬆ puis « Sur l'écran d'accueil ».", "en": "In Safari: tap Share ⬆ then “Add to Home Screen”." },
    "install.desktop": { "ar": "حاسوب ويندوز أو ماك", "fr": "Ordinateur Windows ou Mac", "en": "Windows or Mac computer" },
    "install.desktop_steps": { "ar": "في Chrome أو Edge: اضغط أيقونة التثبيت في شريط العنوان، أو القائمة ⋮ ثم «تثبيت».", "fr": "Dans Chrome ou Edge : cliquez l'icône d'installation dans la barre d'adresse, ou le menu ⋮ puis « Installer ».", "en": "In Chrome or Edge: click the install icon in the address bar, or the ⋮ menu then “Install”." },
    "install.scan": { "ar": "امسح الرمز بهاتفك لفتح هذه الصفحة عليه.", "fr": "Scannez le code avec votre téléphone pour y ouvrir cette page.", "en": "Scan the code with your phone to open this page there." },
    "install.copy_link": { "ar": "نسخ الرابط", "fr": "Copier le lien", "en": "Copy link" },
    "install.copied": { "ar": "تم نسخ الرابط", "fr": "Lien copié", "en": "Link copied" },
    "install.share_title": { "ar": "رابط تثبيت التطبيق", "fr": "Lien d'installation de l'application", "en": "App install link" },
    "install.share_hint": { "ar": "أرسل هذا الرابط إلى الطاقم ليثبّتوا التطبيق على هواتفهم أو حواسيبهم.", "fr": "Envoyez ce lien à l'équipe pour installer l'application sur leurs téléphones ou ordinateurs.", "en": "Send this link to staff so they can install the app on their phones or computers." }
}
```

Run: `node scripts/i18n-add.mjs <scratch>/install-keys.json && npm run i18n:check` — pass.

- [ ] **Step 4: `resources/js/Pages/Public/Install.vue`**

```vue
<script setup>
import { computed, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { useInstallPrompt } from '@/Composables/useInstallPrompt';

const props = defineProps({
    installUrl: { type: String, required: true },
    qrSvg: { type: String, required: true },
});

const { t } = useI18n();
const page = usePage();
const { canPrompt, installed, platform, promptInstall } = useInstallPrompt();
const signedIn = computed(() => Boolean(page.props.auth?.user));

// The detected device first; the others stay one tap away.
const devices = computed(() => {
    const all = ['android', 'ios', 'desktop'];
    return [platform, ...all.filter((key) => key !== platform)];
});

const copied = ref(false);
async function copyLink() {
    try {
        await navigator.clipboard.writeText(props.installUrl);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 2000);
    } catch { /* clipboard blocked: the link is shown as text below */ }
}
</script>

<template>
    <Head :title="t('install.title')" />
    <GuestLayout>
        <div class="space-y-5">
            <div class="text-center">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('install.title') }}</h1>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">{{ t('install.lead') }}</p>
            </div>

            <div v-if="installed" class="rounded-xl bg-emerald-50 p-4 text-center text-sm text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300">
                {{ t('install.installed') }}
                <Link :href="signedIn ? '/dashboard' : route('login')" class="mt-3 flex min-h-11 items-center justify-center rounded-lg bg-primary-600 font-semibold text-white hover:bg-primary-700">{{ t('install.open_app') }}</Link>
            </div>

            <button v-else-if="canPrompt" type="button"
                class="flex min-h-12 w-full items-center justify-center rounded-xl bg-primary-600 text-base font-semibold text-white shadow-sm hover:bg-primary-700"
                @click="promptInstall">
                {{ t('install.button') }}
            </button>

            <div class="space-y-2">
                <details v-for="key in devices" :key="key" :open="key === platform"
                    class="rounded-xl bg-slate-50 px-4 py-3 ring-1 ring-slate-200 dark:bg-slate-800/50 dark:ring-slate-700">
                    <summary class="min-h-6 cursor-pointer text-sm font-semibold text-slate-800 dark:text-slate-200">{{ t(`install.${key}`) }}</summary>
                    <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">{{ t(`install.${key}_steps`) }}</p>
                </details>
            </div>

            <div class="flex flex-col items-center gap-2 border-t border-slate-200 pt-4 dark:border-slate-700">
                <!-- eslint-disable-next-line vue/no-v-html — SVG generated by our server from our own URL -->
                <div class="rounded-lg bg-white p-2" v-html="qrSvg" />
                <p class="text-center text-xs text-slate-500 dark:text-slate-400">{{ t('install.scan') }}</p>
                <button type="button" class="min-h-11 rounded-lg px-3 text-sm font-semibold text-primary-700 hover:bg-primary-50 dark:text-primary-300 dark:hover:bg-primary-500/10" @click="copyLink">
                    {{ copied ? t('install.copied') : t('install.copy_link') }}
                </button>
                <p class="break-all text-center font-mono text-xs text-slate-500 dark:text-slate-400" dir="ltr">{{ installUrl }}</p>
            </div>
        </div>
    </GuestLayout>
</template>
```

- [ ] **Step 5: Run tests + build**

Run: `npm run build && php artisan test --filter=PwaTest` — 9 passed. Browser (probe server): open `/install` signed out at 393 px and 1440 px — QR visible, the detected device's steps open, copy works; Playwright `Pixel 7` device descriptor shows Android steps first, `iPhone 15` shows iPhone steps first.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/PwaController.php routes/web.php resources/js/Pages/Public/Install.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/PwaTest.php
git commit -m "feat(pwa): shareable install page with device steps and QR code"
```

---

### Task 5: Entry points — user menu + Settings card

**Files:**
- Modify: `resources/js/Layouts/AppShell.vue` (user `Dropdown` `#content`, ~line 343)
- Create: `resources/js/Components/InstallLinkCard.vue`
- Modify: `resources/js/Pages/Settings/General.vue` — **only after the owner has committed their pending changes to this file**

**Interfaces:**
- Consumes: route `install`, i18n `install.*` (Task 4), `useInstallPrompt().installed`, shared prop `isDesktop`.

- [ ] **Step 1: User menu item** — in AppShell's user dropdown `#content`, before the logout link:

```html
                        <DropdownLink v-if="!page.props.isDesktop && !installed" :href="route('install')">{{ t('install.button') }}</DropdownLink>
```

and in the script: `import { useInstallPrompt } from '@/Composables/useInstallPrompt';` + `const { installed } = useInstallPrompt();`.

- [ ] **Step 2: `resources/js/Components/InstallLinkCard.vue`**

```vue
<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

// Settings → General: the link staff open to install the app, with a copy
// button. The QR code lives on the install page itself (open it to scan).
const { t } = useI18n();
const url = route('install');
const copied = ref(false);
async function copy() {
    try {
        await navigator.clipboard.writeText(url);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 2000);
    } catch { /* blocked: the link is selectable text */ }
}
</script>

<template>
    <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('install.share_title') }}</h2>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">{{ t('install.share_hint') }}</p>
        <div class="mt-3 flex flex-wrap items-center gap-2">
            <code class="min-w-0 flex-1 break-all rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-700 dark:bg-slate-800 dark:text-slate-300" dir="ltr">{{ url }}</code>
            <button type="button" class="min-h-10 rounded-lg px-3 text-sm font-semibold text-primary-700 ring-1 ring-primary-200 hover:bg-primary-50 dark:text-primary-300 dark:ring-primary-500/30 dark:hover:bg-primary-500/10" @click="copy">
                {{ copied ? t('install.copied') : t('install.copy_link') }}
            </button>
            <a :href="url" target="_blank" class="min-h-10 rounded-lg px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">{{ t('install.title') }} ↗</a>
        </div>
    </section>
</template>
```

- [ ] **Step 3: Place the card in Settings → General (after owner's commit)**

Confirm `git status --short resources/js/Pages/Settings/General.vue` is clean on `main` (owner committed). Then in the worktree: import `InstallLinkCard` and render `<InstallLinkCard v-if="!$page.props.isDesktop" />` as the first block of the page's main content (above the first settings card). If the file is still dirty on `main`, skip this step and report it.

- [ ] **Step 4: Build + check**

Run: `npm run build`. Browser: user menu shows "Install app" on the web; Settings → General shows the card; Copy works. Run `php artisan test --filter=Settings` to make sure settings page tests still pass.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Layouts/AppShell.vue resources/js/Components/InstallLinkCard.vue resources/js/Pages/Settings/General.vue
git commit -m "feat(pwa): install link in the user menu and Settings"
```

---

### Task 6: Help Center article (ar/fr/en)

**Files:**
- Create: `resources/help/ar/getting-started/install-app.md`, `resources/help/fr/getting-started/install-app.md`, `resources/help/en/getting-started/install-app.md`
- Modify: `resources/help/topics.php:9` (add `'install-app'` to getting-started articles)

- [ ] **Step 1: Arabic article** (format: `resources/help/README.md`)

```markdown
---
title: كيف أثبّت التطبيق على هاتفي أو حاسوبي
summary: أيقونة للتطبيق على الشاشة الرئيسية أو سطح المكتب، تفتحه بدون شريط عنوان.
pages: [dashboard, settings.general]
keywords: [تثبيت, تطبيق, هاتف, أيقونة, الشاشة الرئيسية, رابط]
related: [getting-started/login]
---

يعمل التطبيق من المتصفح، ويمكن تثبيته كأيقونة تفتحه في نافذته الخاصة. يحتاج دائماً إلى الإنترنت.

:::step افتح رابط التثبيت
من قائمة حسابك اختر «تثبيت التطبيق»، أو افتح الرابط الذي أرسله لك مسؤول النادي. يمكنك أيضاً مسح الرمز الظاهر في الصفحة بهاتفك.
:::

:::step اضغط «تثبيت التطبيق»
في Chrome و Edge و Brave يظهر الزر مباشرة. على آيفون: في Safari اضغط زر المشاركة ثم «إضافة إلى الشاشة الرئيسية».
:::

:::step افتحه من الأيقونة
تجد أيقونة النادي على الشاشة الرئيسية أو في قائمة ابدأ. سجّل الدخول مرة واحدة.
:::

:::tip
مسؤول النادي يجد الرابط في الإعدادات ← عام، مع زر للنسخ، ليرسله إلى الطاقم.
:::
```

- [ ] **Step 2: French and English twins** — same front matter keys and the same three steps + tip, translated (fr: « Comment installer l'application sur mon téléphone ou mon ordinateur », en: "How do I install the app on my phone or computer"); `keywords` in each language.

- [ ] **Step 3: Register** — in `topics.php` change getting-started articles to `['login', 'find-your-way', 'profile-password', 'install-app']`.

- [ ] **Step 4: Tests**

Run: `php artisan test --filter=Help` — help tests pass (they check twins/front matter). If a test requires every `pages` route to exist, keep only existing route names (`php artisan route:list --name=settings` to confirm `settings.general`; drop it if absent).

- [ ] **Step 5: Commit**

```bash
git add resources/help/ar/getting-started/install-app.md resources/help/fr/getting-started/install-app.md resources/help/en/getting-started/install-app.md resources/help/topics.php
git commit -m "docs(help): installing the web app"
```

---

### Task 7: Full check, merge, deploy note

- [ ] **Step 1:** `npm run test:js`, `npm run i18n:check`, full PHP suite `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit` — all green.
- [ ] **Step 2:** Browser on the probe server (127.0.0.1 is a secure context): manifest loads (`/manifest.webmanifest` JSON, icons 200), SW controls the page after one reload, offline navigation shows the offline page, `/install` works signed out. The real install prompt needs a real browser: after deploy, the owner opens `/install` in Chrome on Android and on Windows and confirms the "Install app" button appears and installs.
- [ ] **Step 3:** Stop the probe server, delete the probe DB.
- [ ] **Step 4:** Merge with `superpowers:finishing-a-development-branch`; before any push `git log --oneline origin/main..main` shows only this work; push only when the owner says so.
- [ ] **Step 5:** Tell the owner how to put it live: section "Update the website to a new version" in `docs/deploy-hostinger.md` (`php deploy/hostinger/package.php D:/ASIREM-web`, upload, `unzip -o`, `php artisan optimize`). After deploy: open `https://irnb.asiremsport.com/install` on a phone.
