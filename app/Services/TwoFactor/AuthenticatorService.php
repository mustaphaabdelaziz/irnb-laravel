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
        // A non-null old timestamp makes google2fa return the matched step (int), never plain true.
        $timestamp = $this->google2fa->verifyKeyNewer($secret, $code, (int) Cache::get($key, 0), 1);

        if ($timestamp === false) {
            return false;
        }

        Cache::put($key, (int) $timestamp, now()->addMinutes(5));

        return true;
    }
}
