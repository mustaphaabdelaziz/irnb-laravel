<?php

namespace App\Http\Controllers;

use App\Models\WebsiteConfig;
use App\Support\ClubIdentity;
use App\Support\PwaIcons;
use App\Support\Theme;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;
use Mpdf\QrCode\Output\Svg;
use Mpdf\QrCode\QrCode;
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
}
