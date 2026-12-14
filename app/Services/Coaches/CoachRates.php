<?php

namespace App\Services\Coaches;

use App\Models\Coach;
use App\Models\TrainingSession;
use Illuminate\Support\Facades\DB;

/** The price of one session for one coach, as frozen on a present line. */
final class CoachRates
{
    /**
     * 0 for a volunteer. A replacement is paid its own price (the coach's
     * default). Otherwise the slot's price for that coach, else the coach's.
     */
    public function for(TrainingSession $session, Coach $coach, bool $replacement): string
    {
        if (! $coach->is_paid) {
            return '0.00';
        }
        $rate = null;
        if (! $replacement && $session->schedule_id !== null) {
            $rate = DB::table('schedule_coaches')
                ->where('training_schedule_id', $session->schedule_id)
                ->where('coach_id', $coach->id)
                ->value('rate');
        }

        return number_format((float) ($rate ?? $coach->default_rate ?? 0), 2, '.', '');
    }
}
