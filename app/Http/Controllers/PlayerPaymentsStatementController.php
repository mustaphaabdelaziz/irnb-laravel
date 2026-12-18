<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Services\Finance\PaymentsStatementData;
use App\Services\Pdf\PdfService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

/**
 * The payments statement (كشف الدفعات): the ticked subscriptions of one player
 * and their payments on one 80 mm ticket. Transactions → view, like a single
 * ticket (config/permissions.php). Not a receipt: never logged.
 */
class PlayerPaymentsStatementController extends Controller
{
    public function __construct(
        private readonly PdfService $pdf,
        private readonly PaymentsStatementData $data,
    ) {}

    public function __invoke(Request $request, Player $player): Response
    {
        $ids = collect(Arr::wrap($request->query('subs')))
            ->map(fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
            ->filter()
            ->unique()
            ->values();
        abort_if($ids->isEmpty(), 404);

        // Every id must be one of this player's obligations: one stranger and nothing prints.
        $lines = $player->playerSubscriptions()
            ->whereKey($ids->all())
            ->with('subscription:id,name,year')
            ->orderBy('year')
            ->orderBy('id')
            ->get();
        abort_if($lines->count() !== $ids->count(), 404);

        $rtl = app()->getLocale() === 'ar';
        $html = view('pdf.payments-statement-ticket', [
            ...$this->data->build($player, $lines, $request->user()),
            'rtl' => $rtl,
        ])->render();

        return $this->pdf->streamRoll($html, "payments-statement-{$player->id}.pdf", $rtl);
    }
}
