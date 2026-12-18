<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school, lycée, university or training centre a player attends
 * (App Configuration list, picked on each school year).
 */
class Institution extends Model
{
    use SerializesClubDates;

    /** In school order. Mirrored by INSTITUTION_TYPES in resources/js/lib/institutions.js. */
    public const TYPES = ['primary', 'middle', 'secondary', 'university', 'vocational'];

    protected $fillable = ['name', 'type', 'wilaya_id', 'city', 'address'];

    public function wilaya(): BelongsTo
    {
        return $this->belongsTo(CountryState::class, 'wilaya_id');
    }

    public function academicYears(): HasMany
    {
        return $this->hasMany(PlayerAcademicYear::class);
    }

    /** A school year points at it: it stays (Venue rule). */
    public function isInUse(): bool
    {
        return $this->academicYears()->exists();
    }

    /** "Name (City)", or the name alone when no city is known. */
    public function label(): string
    {
        return $this->city ? "{$this->name} ({$this->city})" : $this->name;
    }

    /**
     * The slim list the academic forms pick from.
     *
     * @return Collection<int, Institution>
     */
    public static function options(): Collection
    {
        return self::query()->orderBy('name')->get(['id', 'name', 'city', 'type']);
    }
}
