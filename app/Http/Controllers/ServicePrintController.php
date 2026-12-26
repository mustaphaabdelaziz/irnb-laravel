<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\ServiceTrip;
use App\Services\Pdf\BoardSignatories;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use App\Services\Services\ServiceLedger;
use App\Services\Services\ServiceLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A service's statement for a free range (finance → view by override; services → view). */
class ServicePrintController extends Controller
{
    public function __construct(private readonly PdfService $pdf) {}

    public function statement(Request $request, Service $service, ServiceLedger $ledgers, ServiceLinks $links): Response
    {
        abort_unless($request->user()->hasPermission('services', 'view'), 403);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);
        [$from, $to] = $data['to'] < $data['from'] ? [$data['to'], $data['from']] : [$data['from'], $data['to']];

        $service->loadMissing('supplier');
        $statement = ServiceLedger::statement($ledgers->build($service), $from, $to);
        $trips = ServiceTrip::query()->whereIn('id', array_column($statement['trips'], 'id'))
            ->with(['branch', 'category', 'group'])->get();
        $described = $links->describe($trips);
        $byId = $trips->keyBy('id');
        $locale = app()->getLocale();

        $html = view('pdf.service-statement', [
            'club' => ClubHeader::data(),
            'rtl' => $locale === 'ar',
            'service' => $service,
            'from' => $from,
            'to' => $to,
            'statement' => $statement,
            'rows' => array_map(function (array $row) use ($byId, $described) {
                $trip = $byId->get($row['id']);

                return $row + [
                    'label' => implode(' · ', array_filter([$described[$row['id']]['label'] ?? null, $trip?->note])),
                    'tags' => implode(' · ', array_filter([$trip?->branch?->localized_name, $trip?->category?->localized_name, $trip?->group?->name])),
                ];
            }, $statement['trips']),
            'signatories' => BoardSignatories::names(),
        ])->render();

        return $this->pdf->stream($html, "service-statement-{$service->id}-{$from}-{$to}.pdf", $locale === 'ar');
    }
}
