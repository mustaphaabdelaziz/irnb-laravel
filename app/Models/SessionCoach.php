<?php

namespace App\Models;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One coach on one training session. `presence` null = not answered. `rate`
 * is the price of this session for this coach, frozen when the line becomes
 * present (see App\Services\Coaches\PresenceRecorder); a replacement line
 * points at the absent line it stands in for (`replaces_id`).
 */
class SessionCoach extends Model
{
    use SerializesClubDates;

    protected $table = 'session_coaches';

    protected $fillable = ['training_session_id', 'coach_id', 'role', 'presence', 'replaces_id', 'rate', 'recorded_by', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'training_session_id' => 'integer',
            'coach_id' => 'integer',
            'replaces_id' => 'integer',
            'role' => CoachRole::class,
            'presence' => CoachPresence::class,
            'rate' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    public function trainingSession(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }

    /** The absent line this one stands in for. */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(SessionCoach::class, 'replaces_id');
    }
}
