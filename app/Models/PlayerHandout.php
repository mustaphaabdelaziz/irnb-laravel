<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A player on a handout's list, with the pieces they took. */
class PlayerHandout extends Model
{
    use SerializesClubDates;

    public const STATE_NOT_TAKEN = 'not_taken';

    public const STATE_PARTIAL = 'partial';

    public const STATE_TAKEN = 'taken';

    public const STATES = [self::STATE_NOT_TAKEN, self::STATE_PARTIAL, self::STATE_TAKEN];

    protected $fillable = ['player_id', 'handout_id', 'taken_at', 'size', 'shirt_number', 'handed_by', 'note'];

    protected function casts(): array
    {
        return ['taken_at' => 'date'];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function handout(): BelongsTo
    {
        return $this->belongsTo(Handout::class);
    }

    public function handedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_by');
    }

    /** The pieces this player took. */
    public function pieces(): BelongsToMany
    {
        return $this->belongsToMany(HandoutPiece::class, 'player_handout_pieces');
    }

    /** Computed, never stored: none ticked, some, or every piece. */
    public static function stateFor(int $ticked, int $total): string
    {
        return match (true) {
            $ticked <= 0 => self::STATE_NOT_TAKEN,
            $ticked >= $total => self::STATE_TAKEN,
            default => self::STATE_PARTIAL,
        };
    }
}
