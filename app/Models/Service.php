<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier's per-trip service (spec 2026-12-25), e.g. "Bus natation".
 * default_price and finance_category_id are money: Finance → view only.
 * It lists the branches, categories and groups it serves (2026-12-26);
 * each trip still carries one of each.
 */
class Service extends Model
{
    use SerializesClubDates;

    protected $fillable = [
        'supplier_id', 'name', 'default_price', 'finance_category_id', 'is_active', 'notes',
    ];

    protected $attributes = ['default_price' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'default_price' => 'decimal:2',
            'is_active' => 'boolean',
            'supplier_id' => 'integer',
            'finance_category_id' => 'integer',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function financeCategory(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'service_branch', 'service_id', 'branch_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'service_category', 'service_id', 'category_id');
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(TrainingGroup::class, 'service_group', 'service_id', 'group_id');
    }

    /**
     * The ids of its branches, categories and groups, sorted. Reads the loaded
     * relations when there (the list eager-loads them).
     *
     * @return array{branch_ids: list<int>, category_ids: list<int>, group_ids: list<int>}
     */
    public function tagIds(): array
    {
        $ids = fn (string $relation) => $this->{$relation}->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        return ['branch_ids' => $ids('branches'), 'category_ids' => $ids('categories'), 'group_ids' => $ids('groups')];
    }

    /** What a new trip takes from the service: the id of a list holding exactly one, else null. */
    public function prefillTags(): array
    {
        $one = fn (array $ids) => count($ids) === 1 ? $ids[0] : null;
        $lists = $this->tagIds();

        return ['branch_id' => $one($lists['branch_ids']), 'category_id' => $one($lists['category_ids']), 'group_id' => $one($lists['group_ids'])];
    }

    public function trips(): HasMany
    {
        return $this->hasMany(ServiceTrip::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ServicePayment::class);
    }

    /** Trips or payments point at it: deleting would lose what is owed or paid — deactivate instead. */
    public function isInUse(): bool
    {
        return $this->trips()->exists() || $this->payments()->exists();
    }
}
