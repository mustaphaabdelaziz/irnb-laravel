<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Apply the saved (or system) light/dark choice before paint to avoid a flash. --}}
        <script>
            (function () {
                try {
                    var t = localStorage.getItem('theme');
                    var dark = t ? t === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
                    document.documentElement.classList.toggle('dark', dark);
                } catch (e) {}
            })();
        </script>

        @php
            $websiteConfig = \App\Models\WebsiteConfig::singleton();
            // Not config('app.name'): that is a technical identifier — it names
            // the desktop app's data folder — not the club.
            $appTitle = \App\Support\ClubIdentity::shortName($websiteConfig);
            $branding = $websiteConfig->branding ?? [];
            // Tab icon: the uploaded site icon, else the club logo, else the product's icon.
            $iconUrl = ($branding['favicon'] ?? null) ?: (($branding['logo'] ?? null) ?: \App\Support\ProductBrand::FAVICON);
            $primaryVars = \App\Support\Theme::cssVars($branding);
            $themeColor = \App\Support\Theme::themeColor($branding);
            $isDesktop = (bool) config('nativephp-internal.running');
        @endphp
        <title inertia>{{ $appTitle }}</title>
        <link rel="icon" type="image/png" href="{{ $iconUrl }}">
        <link rel="apple-touch-icon" href="{{ $isDesktop ? $iconUrl : route('pwa.icon', '192', false) }}">

        <!-- Fonts (Inter, Cairo, Noto Sans Arabic) are bundled by Vite from app.js — no CDN, works offline. -->
        <meta name="theme-color" content="{{ $themeColor }}">
        <meta name="color-scheme" content="light dark">
        @unless ($isDesktop)
            {{-- Installable web app: manifest + home-screen icon (phones, Chrome/Edge on computers). --}}
            <link rel="manifest" href="{{ route('pwa.manifest', [], false) }}">
            <meta name="mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-title" content="{{ $appTitle }}">
        @endunless

        <!-- Club primary color. Tailwind strips @layer at build, so app.css's default
             :root loads after this and would win on source order — use :root:root
             (specificity 0-2-0) so the saved club color reliably overrides it. -->
        <style>:root:root { {!! $primaryVars !!} }</style>

        <!-- Scripts -->
        @routes
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
