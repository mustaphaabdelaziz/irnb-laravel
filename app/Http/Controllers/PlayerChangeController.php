<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Services\Finance\PlayerChangeLedger;
use App\Support\PlayerTab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settle the change the club owes a player (spec 2026-12-18, P5). Finance → add. */
class PlayerChangeController extends Controller
{
    public function __construct(private readonly PlayerChangeLedger $ledger) {}

    public function giveBack(Request $request, Player $player): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->ledger->giveBack(
            $player,
            (float) $validated['amount'],
            isset($validated['finance_account_id']) ? (int) $validated['finance_account_id'] : null,
            $validated['description'] ?? null,
            $request->user(),
        );

        return redirect()->to(PlayerTab::url($player, PlayerTab::MONEY))->with('success', 'flash.change_given_back');
    }

    public function apply(Request $request, Player $player): RedirectResponse
    {
        $validated = $request->validate([
            // In the order the change pays them.
            'player_subscription_ids' => ['required', 'array', 'min:1', 'max:50'],
            'player_subscription_ids.*' => ['integer', 'distinct', 'exists:player_subscriptions,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->ledger->apply(
            $player,
            array_map('intval', $validated['player_subscription_ids']),
            (float) $validated['amount'],
            isset($validated['finance_account_id']) ? (int) $validated['finance_account_id'] : null,
            $validated['description'] ?? null,
            $request->user(),
        );

        return redirect()->to(PlayerTab::url($player, PlayerTab::MONEY))->with('success', 'flash.change_applied');
    }
}
