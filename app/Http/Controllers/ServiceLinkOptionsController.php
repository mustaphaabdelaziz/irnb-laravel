<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Services\Services\ServiceLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The trip form's link picker: what happened on a given day (spec 2026-12-25, D2). */
class ServiceLinkOptionsController extends Controller
{
    public function __invoke(Request $request, Service $service, ServiceLinks $links): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['options' => $links->options($data['date'])]);
    }
}
