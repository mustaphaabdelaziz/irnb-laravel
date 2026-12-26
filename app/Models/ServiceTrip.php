<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One trip of a service, recorded by hand. price is frozen when saved.
 * linked_type / linked_id point, for information only, at the session,
 * match or activity the trip served (spec 2026-12-25, D2).
 */
class ServiceTrip extends Model
{
    use SerializesClubDates;

    public const LINK_TYPES = ['training_session', 'game', 'activity'];

    protected $fillable = [
        'service_id', 'date', 'price', 'linked_type', 'linked_id',
        'branch_id', 'category_id', 'group_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'service_id' => 'integer',
            'linked_id' => 'integer',
            'branch_id' => 'integer',
            'category_id' => 'integer',
            'group_id' => 'integer',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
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

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
