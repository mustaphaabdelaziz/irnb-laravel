<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An old typed coach name the linking tool handled: linked to a coach, or skipped (coach_id null). */
class CoachNameLink extends Model
{
    use SerializesClubDates;

    protected $fillable = ['name', 'coach_id', 'rate', 'sessions_linked', 'created_by'];

    protected function casts(): array
    {
        return ['coach_id' => 'integer', 'rate' => 'decimal:2', 'sessions_linked' => 'integer'];
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }
}
