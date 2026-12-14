<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A hand-entered bonus (amount > 0) or deduction (amount < 0) of a paid coach. */
class CoachAdjustment extends Model
{
    use SerializesClubDates;

    protected $fillable = ['coach_id', 'date', 'amount', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['coach_id' => 'integer', 'amount' => 'decimal:2', 'created_by' => 'integer'];
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }
}
