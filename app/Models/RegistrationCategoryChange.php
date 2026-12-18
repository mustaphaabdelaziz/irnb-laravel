<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One category change of a branch registration. The registration keeps the current
 * category; these lines are its past. Writes go through App\Services\Player\CategoryHistory.
 */
class RegistrationCategoryChange extends Model
{
    use SerializesClubDates;

    /** Applied from the «تغيير الفئات» review page, dated at season start. */
    public const ORIGIN_REVIEW = 'review';

    /** Any other writer (player form, bulk edit), dated the day of the change. */
    public const ORIGIN_MANUAL = 'manual';

    protected $fillable = [
        'branch_registration_id',
        'from_category_id',
        'to_category_id',
        'changed_on',
        'user_id',
        'origin',
    ];

    protected function casts(): array
    {
        return [
            'changed_on' => 'date:Y-m-d',
            'branch_registration_id' => 'integer',
            'from_category_id' => 'integer',
            'to_category_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(BranchRegistration::class, 'branch_registration_id');
    }

    public function fromCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'from_category_id');
    }

    public function toCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'to_category_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
