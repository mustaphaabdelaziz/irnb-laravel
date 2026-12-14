<?php

namespace App\Models;

use App\Enums\CoachKind;
use App\Models\Concerns\SerializesClubDates;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A coach of the club: an outside person, a club player, a board member or an
 * app user, paid per session or a volunteer. `name` is the display name: typed
 * for an outside person, otherwise a copy of the linked person's name that the
 * Player, User and BoardMember models keep in step (it survives the link being
 * deleted). `user_id` is the login link of any kind: TeamAccess matches it.
 */
class Coach extends Model
{
    use SerializesClubDates;

    protected $fillable = [
        'kind', 'player_id', 'board_member_id', 'user_id', 'name', 'phone',
        'is_paid', 'default_rate', 'withholding_rate', 'bank_name', 'rib', 'notes', 'is_active',
    ];

    protected $attributes = ['is_paid' => false, 'is_active' => true, 'withholding_rate' => 0];

    protected function casts(): array
    {
        return [
            'kind' => CoachKind::class,
            'player_id' => 'integer',
            'board_member_id' => 'integer',
            'user_id' => 'integer',
            'is_paid' => 'boolean',
            'is_active' => 'boolean',
            'default_rate' => 'decimal:2',
            'withholding_rate' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Coach $coach) {
            if ($coach->kind !== CoachKind::Player) {
                $coach->player_id = null;
            }
            if ($coach->kind !== CoachKind::BoardMember) {
                $coach->board_member_id = null;
            }
            [$name, $phone] = $coach->linkedIdentity();
            if ($name !== null && $name !== '') {
                $coach->name = $name;
            }
            if (blank($coach->phone) && filled($phone)) {
                $coach->phone = $phone;
            }
        });
    }

    /** Every season's team rows; filter the pivot by season_start_year for one season. */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_coaches')
            ->withPivot(['season_start_year', 'role'])->withTimestamps();
    }

    /** The branches (sports) this coach coaches, picked on the coach form. */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_coach');
    }

    /** Loads the branch names pickerDescription() reads. */
    public function scopeWithPickerBranches($query): void
    {
        $query->with('branches:id,name,name_ar,name_fr,name_en');
    }

    /**
     * The coach pickers' second line: the coach's branches, then the kind
     * ("Swimming · Outside person"). Eager-load `branches` first.
     */
    public function pickerDescription(): string
    {
        $branches = $this->branches->sortBy('id')->map(fn (Branch $b) => $b->localized_name)->implode(app()->getLocale() === 'ar' ? '، ' : ', ');

        return implode(' · ', array_filter([$branches, UiLang::get('coach.kind.'.$this->kind->value)]));
    }

    /** The weekly slots this coach is on (pivot role, rate). */
    public function schedules(): BelongsToMany
    {
        return $this->belongsToMany(TrainingSchedule::class, 'schedule_coaches')->withPivot(['role', 'rate'])->withTimestamps();
    }

    public function sessionLines(): HasMany
    {
        return $this->hasMany(SessionCoach::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(CoachAdjustment::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CoachPayment::class);
    }

    /** On a team (any season), a weekly slot or a session, or with money records: deactivate instead of deleting. */
    public function isInUse(): bool
    {
        return DB::table('team_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('schedule_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('session_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('coach_adjustments')->where('coach_id', $this->id)->exists()
            || DB::table('coach_payments')->where('coach_id', $this->id)->exists();
    }

    /** A linked kind whose person was deleted: the stored name is all that is left. */
    public function hasLostLink(): bool
    {
        return match ($this->kind) {
            CoachKind::Player => $this->player_id === null,
            CoachKind::BoardMember => $this->board_member_id === null,
            CoachKind::User => $this->user_id === null,
            default => false,
        };
    }

    /** @return array{0: ?string, 1: ?string} the linked person's name and first phone */
    public function linkedIdentity(): array
    {
        if ($this->kind === CoachKind::Player && $this->player_id) {
            $player = Player::query()->find($this->player_id, ['id', 'phones', ...Player::NAME_COLUMNS]);

            return $player ? [$player->fullname, self::firstPhone($player->phones)] : [null, null];
        }
        if ($this->kind === CoachKind::BoardMember && $this->board_member_id) {
            $member = BoardMember::query()->withPlayer()->find($this->board_member_id);

            return $member ? [$member->name, $member->phone ?: null] : [null, null];
        }
        if ($this->kind === CoachKind::User && $this->user_id) {
            $user = User::query()->find($this->user_id);

            return $user ? [$user->fullname, self::firstPhone($user->phones)] : [null, null];
        }

        return [null, null];
    }

    public static function syncPlayerName(Player $player): void
    {
        $name = $player->fullname;
        static::query()->where('player_id', $player->id)->update(['name' => $name]);
        $members = BoardMember::query()->where('player_id', $player->id)->pluck('id');
        if ($members->isNotEmpty()) {
            static::query()->whereIn('board_member_id', $members)->update(['name' => $name]);
        }
    }

    public static function syncUserName(User $user): void
    {
        static::query()->where('kind', CoachKind::User->value)->where('user_id', $user->id)
            ->update(['name' => $user->fullname]);
    }

    public static function syncBoardMemberName(BoardMember $member): void
    {
        $name = BoardMember::query()->withPlayer()->find($member->id)?->name ?? $member->name;
        static::query()->where('board_member_id', $member->id)->update(['name' => $name]);
    }

    private static function firstPhone(mixed $phones): ?string
    {
        $first = is_array($phones) ? ($phones[0] ?? null) : null;

        return is_string($first) && $first !== '' ? $first : null;
    }
}
