<?php

namespace Tests\Support;

use App\Enums\CoachKind;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Coach;
use App\Models\Role;
use App\Models\SessionCoach;
use App\Models\TrainingSchedule;
use App\Models\TrainingSession;
use App\Models\User;

/** Coaches, weekly slots, sessions and coach lines for the coach presence tests. Use with AttendanceFixtures. */
trait CoachPresenceFixtures
{
    private int $coachSeq = 0;

    private function coach(array $extra = []): Coach
    {
        return Coach::create($extra + ['kind' => CoachKind::External->value, 'name' => 'Coach '.(++$this->coachSeq)]);
    }

    private function paidCoach(string $rate = '1500', array $extra = []): Coach
    {
        return $this->coach($extra + ['is_paid' => true, 'default_rate' => $rate]);
    }

    private function slot(Category $category, int $weekday, array $extra = []): TrainingSchedule
    {
        return TrainingSchedule::create($extra + [
            'category_id' => $category->id, 'weekday' => $weekday, 'start_time' => '18:00', 'end_time' => '19:30',
            'valid_from' => '2026-01-01',
        ]);
    }

    private function training(Category $category, string $date, array $extra = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'category_id' => $category->id, 'date' => $date, 'start_time' => '18:00', 'end_time' => '19:30',
            'kind' => SessionKind::Regular, 'state' => SessionState::Planned,
        ], $extra));
    }

    private function line(TrainingSession $session, Coach $coach, array $extra = []): SessionCoach
    {
        return SessionCoach::create($extra + ['training_session_id' => $session->id, 'coach_id' => $coach->id, 'role' => 'head']);
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }
}
