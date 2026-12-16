<?php

namespace App\Models;

use App\Contracts\TargetsPlayers;
use App\Models\Concerns\CoversPlayerStatuses;
use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A free item given to players (a uniform, a gift): tracked taken / not taken, never money. */
class Handout extends Model implements TargetsPlayers
{
    use CoversPlayerStatuses;
    use SerializesClubDates;

    protected $fillable = ['name', 'details', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_handout');
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_handout');
    }

    /** The player statuses it is limited to. None: every status but `left`. */
    public function statuses(): BelongsToMany
    {
        return $this->belongsToMany(PlayerStatus::class, 'handout_player_status');
    }

    public function pieces(): HasMany
    {
        return $this->hasMany(HandoutPiece::class)->orderBy('sort_order')->orderBy('id');
    }

    public function playerHandouts(): HasMany
    {
        return $this->hasMany(PlayerHandout::class);
    }

    /** Same rule as Subscription::appliesTo: Player::scopeEligibleFor. */
    public function appliesTo(Player $player, bool $anyCategory = false): bool
    {
        return Player::query()->whereKey($player->id)->eligibleFor($this, $anyCategory)->exists();
    }

    /** Whether any player has taken any piece of it. */
    public function hasTicks(): bool
    {
        return DB::table('player_handout_pieces')
            ->join('player_handouts', 'player_handouts.id', '=', 'player_handout_pieces.player_handout_id')
            ->where('player_handouts.handout_id', $this->id)
            ->exists();
    }
}
