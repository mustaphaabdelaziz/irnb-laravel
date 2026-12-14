<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use App\Support\CategoryLabels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A club team: a sport (branch), one or more age categories (Minimes play with
 * Cadets) and a name ("Équipe A"). The categories are equal: none is the main one.
 * Permanent; its roster and coaches are kept per season. A player of another
 * category may be on the roster (playing up).
 */
class Team extends Model
{
    use SerializesClubDates;

    /** Joins the categories in labels: «Cadets + Minimes». */
    public const CATEGORY_GLUE = ' + ';

    protected $fillable = ['branch_id', 'name', 'default_game_format_id', 'archived'];

    protected function casts(): array
    {
        return ['archived' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** In name order, as they are shown. */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class)->orderBy('categories.name')->orderBy('categories.id');
    }

    /** @return list<int> */
    public function categoryIds(): array
    {
        return array_map('intval', $this->categories->modelKeys());
    }

    /** «Cadets + Minimes»: the categories' localized names. */
    public function categoryNames(): string
    {
        return $this->categories->map(fn (Category $c) => $c->localized_name)->implode(self::CATEGORY_GLUE);
    }

    public function defaultFormat(): BelongsTo
    {
        return $this->belongsTo(GameFormat::class, 'default_game_format_id');
    }

    /** Every season's roster rows; use rosterFor() for one season. */
    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'team_players')
            ->withPivot(['season_start_year', 'shirt_number'])->withTimestamps();
    }

    public function rosterFor(int $season): BelongsToMany
    {
        return $this->players()->wherePivot('season_start_year', $season);
    }

    /** Every season's coach rows; use coachesFor() for one season. */
    public function coaches(): BelongsToMany
    {
        return $this->belongsToMany(Coach::class, 'team_coaches')
            ->withPivot(['season_start_year', 'role'])->withTimestamps();
    }

    public function coachesFor(int $season): BelongsToMany
    {
        return $this->coaches()->wherePivot('season_start_year', $season);
    }

    public function competitions(): HasMany
    {
        return $this->hasMany(Competition::class);
    }

    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }

    /** "Team · Cadets + Minimes", the sport added to a category whose name another sport repeats. Eager-load categories for lists. */
    public function labelWith(CategoryLabels $labels): string
    {
        $categories = $this->categories->map(fn (Category $c) => $labels->of($c->id))->filter()->implode(self::CATEGORY_GLUE);

        return $categories === '' ? $this->name : $this->name.' · '.$categories;
    }
}
