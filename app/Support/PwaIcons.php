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
