<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a change line settled (spec 2026-12-18, P5): given back in cash
 * (transaction_id = the change_returned expense) or used for a payment
 * (transaction_id = the change_applied expense, applied_transaction_id = the payment).
 */
class PlayerChangeSettlement extends Model
{
    use SerializesClubDates;

    public const CASH_BACK = 'cash_back';

    public const APPLIED = 'applied';

    protected $fillable = [
        'player_change_owed_id', 'kind', 'amount', 'transaction_id', 'applied_transaction_id', 'user_id',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function changeOwed(): BelongsTo
    {
        return $this->belongsTo(PlayerChangeOwed::class, 'player_change_owed_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function appliedTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'applied_transaction_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
