<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** One piece of a handout (shirt, shorts, socks). */
class HandoutPiece extends Model
{
    use SerializesClubDates;

    protected $fillable = ['handout_id', 'name', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    public function handout(): BelongsTo
    {
        return $this->belongsTo(Handout::class);
    }

    /** Whether any player has taken this piece. */
    public function isTicked(): bool
    {
        return DB::table('player_handout_pieces')->where('handout_piece_id', $this->id)->exists();
    }
}
