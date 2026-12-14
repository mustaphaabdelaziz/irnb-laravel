<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Services\Coaches\CoachPresenceSheet;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The monthly coach presence sheet, A4 landscape (coaches → view; no money). */
class CoachPresenceSheetController extends Controller
{
    public function __invoke(Request $request, CoachPresenceSheet $sheet, PdfService $pdf): Response
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $branch = isset($data['branch_id']) ? Branch::find($data['branch_id']) : null;
        $locale = app()->getLocale();

        $html = view('pdf.coach-presence-sheet', [
            'club' => ClubHeader::data(),
            'branch' => $branch?->localized_name,
            'monthLabel' => CarbonImmutable::createFromFormat('!Y-m', $data['month'])->locale($locale)->translatedFormat('F Y'),
            'rtl' => $locale === 'ar',
            ...$sheet->build($data['month'], $branch?->id),
        ])->render();

        return $pdf->stream($html, "coach-presence-{$data['month']}.pdf", $locale === 'ar', true);
    }
}
