<?php

namespace App\Models;

use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Concerns\SerializesClubDates;
use App\Services\Attendance\GenerationMarks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One training of one branch on one date. `date`/`moved_from` are 'Y-m-d' strings and times
 * 'H:i' strings (see the create_attendance_tables migration). `category_id` is
 * the primary category; `categories()` holds every category taking part (only
 * pre-season sessions have more than one).
 */
class TrainingSession extends Model
{
    use SerializesClubDates;

    protected $fillable = [
        'branch_id', 'category_id', 'group_id', 'schedule_id', 'date', 'start_time', 'end_time', 'kind', 'state',
        'cancel_reason', 'moved_from', 'coach', 'title', 'notes', 'roster_status_ids',
    ];

    protected function casts(): array
    {
        // roster_status_ids: player_statuses ids of the expected roster; null = the settings' default (see Roster).
        return ['kind' => SessionKind::class, 'state' => SessionState::class, 'roster_status_ids' => 'array', 'group_id' => 'integer'];
    }

    protected static function booted(): void
    {
        // Every session is in the pivot with its primary category, so lists,
        // rosters and slot checks can read the pivot alone. (The generator
        // inserts rows without models and fills the pivot itself.)
        static::created(function (TrainingSession $session) {
            DB::table('training_session_category')->insertOrIgnore([
                'training_session_id' => $session->id,
                'category_id' => $session->category_id,
            ]);
            GenerationMarks::forgetSlots([$session->category_id], [$session->date]);
        });

        // A session that leaves a slot (moved, re-assigned to another branch or category, deleted) may free
        // it for the generator, in its old and new month, for every category
        // taking part: those months are generated again on the next view.
        static::updated(function (TrainingSession $session) {
            if ($session->wasChanged(['branch_id', 'date', 'start_time', 'category_id', 'moved_from'])) {
                $session->forgetGenerationMarks();
            }
        });
        static::deleting(fn (TrainingSession $session) => $session->forgetGenerationMarks());
    }

    /** Drops the generation marks of every month and category this session's slot touches. */
    public function forgetGenerationMarks(): void
    {
        GenerationMarks::forgetSlots(
            [
                ...DB::table('training_session_category')->where('training_session_id', $this->id)->pluck('category_id')->all(),
                $this->category_id,
                $this->getOriginal('category_id'),
            ],
            [$this->date, $this->getOriginal('date'), $this->moved_from, $this->getOriginal('moved_from')],
        );
    }

    /** The branch (sport) whose members make the roster; null = the whole club. */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The training group whose members make the roster; null = the whole category. */
    public function group(): BelongsTo
    {
        return $this->belongsTo(TrainingGroup::class, 'group_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'training_session_category');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(TrainingSchedule::class, 'schedule_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /** The coaches of this session, answered or not. */
    public function coachLines(): HasMany
    {
        return $this->hasMany(SessionCoach::class, 'training_session_id');
    }

    /** Planned sessions nobody has marked yet (no player mark, no coach answer): safe to delete and regenerate. */
    public function scopeUnmarkedPlanned(Builder $query): void
    {
        $query->where('state', SessionState::Planned->value)
            ->whereDoesntHave('attendances')
            ->whereDoesntHave('coachLines', fn (Builder $lines) => $lines->whereNotNull('presence'));
    }

    /** Sessions the category takes part in: its own and joint pre-season ones. */
    public function scopeIncludingCategory(Builder $query, int $categoryId): void
    {
        $query->whereIn('training_sessions.id', DB::table('training_session_category')
            ->select('training_session_id')
            ->where('category_id', $categoryId));
    }

    /** @return array<int, int> sorted ids of every category in the session */
    public function categoryIds(): array
    {
        $ids = $this->relationLoaded('categories')
            ? $this->categories->modelKeys()
            : $this->categories()->pluck('categories.id')->all();
        $ids = array_map('intval', $ids !== [] ? $ids : [$this->category_id]);
        sort($ids);

        return $ids;
    }

    /** @return Collection<int, Category> every category taking part, primary first then by id */
    public function orderedCategories(): Collection
    {
        if (! $this->relationLoaded('categories')) {
            $this->load('categories');
        }

        return $this->categories
            ->sortBy(fn (Category $c) => $c->id === $this->category_id ? 0 : $c->id)
            ->values();
    }
}
