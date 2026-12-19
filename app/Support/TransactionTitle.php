<?php

namespace App\Support;

use App\Models\Player;
use App\Models\Transaction;
use Illuminate\Support\Str;

/**
 * The label a transaction is known by on screens, receipts and exports.
 *
 * A title typed by the user wins. Transactions the app records by itself
 * (subscription payments, donations, debt payments, equipment purchases,
 * imports) carry none, so their label is built here at render time — in the
 * viewer's language — rather than stored, which would freeze it in whatever
 * language the recorder happened to use.
 *
 * Reads only relations the caller eager-loaded (RELATIONS); it never
 * lazy-loads, so labelling a page of rows costs no extra queries.
 */
final class TransactionTitle
{
    /**
     * The only category slugs the app itself generates (see PlayerController,
     * TransactionController). Any other slug is free text a user typed as a
     * finance category name, and must never be looked up in the UI catalog —
     * it could collide with an unrelated key there (paid, cancel, all…).
     */
    private const SYSTEM_CATEGORY_SLUGS = [
        'subscription', 'donation', 'debt_payment',
        'change_owed', 'change_returned', 'change_applied',
    ];

    /** Eager loads that for() and decorate() read. */
    public const RELATIONS = [
        'financeCategory',
        'relatedPlayer:id,firstname,lastname,nickname,father,grandfather,gender,membership_id',
        'playerSubscription:id,subscription_id,label,year',
        'playerSubscription.subscription:id,name,year',
    ];

    public static function for(Transaction $transaction): string
    {
        if (filled($transaction->title)) {
            return (string) $transaction->title;
        }

        $parts = [
            self::categoryLabel($transaction),
            self::subscriptionLabel($transaction),
            self::player($transaction)?->fullname,
        ];

        return implode(' · ', array_filter($parts, fn (?string $part) => filled($part)));
    }

    /**
     * Adds display_title and player_summary for the UI, then drops the helper
     * relations so they are not serialized: PlayerSubscription appends
     * accessors that would lazy-load once per row.
     *
     * The returned model carries two non-column attributes (display_title,
     * player_summary) and must not be saved.
     */
    public static function decorate(Transaction $transaction): Transaction
    {
        $player = self::player($transaction);

        $transaction->setAttribute('display_title', self::for($transaction));
        $transaction->setAttribute('player_summary', $player ? [
            'id' => $player->id,
            'name' => $player->fullname,
            'membership_id' => $player->membership_id,
        ] : null);

        return $transaction->unsetRelation('relatedPlayer')->unsetRelation('playerSubscription');
    }

    /** The linked player, only when the transaction really points at one. */
    private static function player(Transaction $transaction): ?Player
    {
        if ($transaction->related_entity_type !== 'Player' || ! $transaction->relationLoaded('relatedPlayer')) {
            return null;
        }

        return $transaction->relatedPlayer;
    }

    public static function categoryLabel(Transaction $transaction): string
    {
        if ($transaction->relationLoaded('financeCategory') && $transaction->financeCategory) {
            return $transaction->financeCategory->localized_name;
        }

        // No category to name it by (not loaded, deleted, never linked). The
        // app's own payment kinds have labels; anything else is named by its
        // type — never by the stored slug, which for an Arabic category name is
        // an unreadable transliteration ("msaryf_ashghal_almkr").
        $slug = (string) $transaction->category;
        if (in_array($slug, self::SYSTEM_CATEGORY_SLUGS, true)) {
            return UiLang::get($slug, Str::headline($slug));
        }

        return UiLang::get((string) ($transaction->transaction_type ?: 'transaction'), 'Transaction');
    }

    /** "Abonnement 2025": the subscription line a payment settles, or null. Reads RELATIONS when loaded. */
    public static function subscriptionLabel(Transaction $transaction): ?string
    {
        if (! $transaction->relationLoaded('playerSubscription') || ! $transaction->playerSubscription) {
            return null;
        }

        $line = $transaction->playerSubscription;
        $subscriptionName = $line->relationLoaded('subscription') ? $line->subscription?->name : null;
        $name = trim((string) ($line->label ?: $subscriptionName));
        $year = $line->year ? (string) $line->year : '';

        // "Dette 2024" already names its year; don't print it twice.
        if ($year === '' || str_contains($name, $year)) {
            return $name !== '' ? $name : null;
        }

        return trim("{$name} {$year}");
    }
}
