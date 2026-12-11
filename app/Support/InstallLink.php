<?php

namespace App\Support;

use Mpdf\QrCode\Output\Svg;
use Mpdf\QrCode\QrCode;

/** The install page's QR code, drawn on the server: no remote QR service. */
class InstallLink
{
    public static function qrSvg(string $url): string
    {
        $svg = (new Svg())->output(new QrCode($url, 'M'), 220);

        return trim((string) preg_replace('/^<\?xml[^>]*>\s*/', '', $svg));
    }
}
