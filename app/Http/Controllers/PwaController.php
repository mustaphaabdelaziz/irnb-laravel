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
