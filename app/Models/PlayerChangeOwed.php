<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * What a player paid beyond what was due, kept as change the club owes them
 * (spec 2026-12-18, P5). Its source is the change_owed income line; each
 * give-back or use is a PlayerChangeSettlement. Remaining = amount − settled.
 */
class PlayerChangeOwed extends Model
{
    use SerializesClubDates;

    public const OPEN = 'open';

    public const SETTLED = 'settled';

    public const CANCELLED = 'cancelled';

    protected $table = 'player_change_owed';

    protected $fillable = [
        'player_id', 'amount', 'settled_amount', 'source_transaction_id', 'payment_group', 'status',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'settled_amount' => 'decimal:2',
        ];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function sourceTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'source_transaction_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(PlayerChangeSettlement::class);
    }

    /** What the club still owes on this line; nothing once cancelled. */
    public function remaining(): float
    {
        if ($this->status === self::CANCELLED) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->amount - (float) $this->settled_amount), 2);
    }

    /** Settled = the sum of its settlements; open again when one was removed. */
    public function refreshSettled(): void
    {
        $settled = round((float) $this->settlements()->sum('amount'), 2);
        $status = match (true) {
            $this->status === self::CANCELLED => self::CANCELLED,
            (int) round($settled * 100) >= (int) round((float) $this->amount * 100) => self::SETTLED,
            default => self::OPEN,
        };

        $this->forceFill(['settled_amount' => $settled, 'status' => $status])->save();
    }

    /** The open change of one player, what players.change_owed caches. */
    public static function openTotalFor(int $playerId): float
    {
        return round((float) static::query()
            ->where('player_id', $playerId)
            ->where('status', self::OPEN)
            ->sum(DB::raw('amount - settled_amount')), 2);
    }
}
