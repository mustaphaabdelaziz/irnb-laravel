<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier's per-trip service (spec 2026-12-25), e.g. "Bus natation".
 * default_price and finance_category_id are money: Finance → view only.
 */
class Service extends Model
{
    use SerializesClubDates;

    protected $fillable = [
        'supplier_id', 'name', 'default_price', 'finance_category_id',
        'branch_id', 'category_id', 'group_id', 'is_active', 'notes',
    ];

    protected $attributes = ['default_price' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'default_price' => 'decimal:2',
            'is_active' => 'boolean',
            'supplier_id' => 'integer',
            'finance_category_id' => 'integer',
            'branch_id' => 'integer',
            'category_id' => 'integer',
            'group_id' => 'integer',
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

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TrainingGroup::class, 'group_id');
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
