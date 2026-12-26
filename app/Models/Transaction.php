<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use App\Observers\TransactionObserver;
use App\Support\Media;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

#[ObservedBy(TransactionObserver::class)]
class Transaction extends Model
{
    use HasFactory;
    use SerializesClubDates;

    /** Eager loads that let the UI label a transaction's cash register. */
    public const FINANCE_ACCOUNT_LABEL = [
        'financeAccount:id,name,branch_id,category_id,is_treasury,is_opening_fund',
        'financeAccount.branch:id,name,name_ar,name_fr,name_en',
        'financeAccount.category:id,name,name_ar,name_fr,name_en',
    ];

    /** Categories the player page records; such rows are corrected there, through the payment paths. */
    public const PLAYER_PAYMENT_CATEGORIES = ['subscription', 'donation', 'debt_payment'];

    /**
     * Change owed to players (spec 2026-12-18, P5): money the club holds for a
     * player. Counted in caisse balances, never in income or expense figures.
     */
    public const CHANGE_OWED = 'change_owed';

    public const CHANGE_RETURNED = 'change_returned';

    public const CHANGE_APPLIED = 'change_applied';

    public const CHANGE_CATEGORIES = [self::CHANGE_OWED, self::CHANGE_RETURNED, self::CHANGE_APPLIED];

    /** The payment method of a payment made with change owed: no new cash came in. */
    public const CHANGE_METHOD = 'change_owed';

    protected $fillable = [
        'title',
        'amount',
        'transaction_date',
        'transaction_type',
        'category',
        'sub_category',
        'payment_method',
        'payment_account',
        'payment_ccp_key',
        'payment_bank_name',
        'payment_holder',
        'payment_reference',
        'supplier_id',
        'invoice_number',
        'invoice_date',
        'cheque_date',
        'board_meeting_id',
        'related_entity_type',
        'related_entity_id',
        'player_subscription_id',
        'payment_group',
        'description',
        'recorded_by_user_id',
        'received_by_user_id',
        'status',
        'archived',
        'replaces_transaction_id',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'receipt_url',
        'receipt_filename',
        'fiscal_year',
        'fiscal_year_id',
        'finance_category_id',
        'finance_account_id',
    ];

    /**
     * Where the page links the uploaded receipt. A stored file is private and only
     * reachable through the authenticated route (host-relative, so it works on the
     * web and in the desktop window). Anything else — a legacy imported link — is
     * kept as it was.
     */
    protected function receiptUrl(): Attribute
    {
        return Attribute::make(get: function ($value, array $attributes) {
            $file = str_replace('\\', '/', (string) ($attributes['receipt_filename'] ?? ''));

            if (str_starts_with($file, 'receipts/') && ! empty($attributes['id'])) {
                return route('transactions.receipt-file.show', $attributes['id'], false);
            }

            return Media::path($value);
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transaction_date' => 'datetime:Y-m-d',
            'invoice_date' => 'date:Y-m-d',
            'cheque_date' => 'date:Y-m-d',
            'archived' => 'boolean',
            'cancelled_at' => 'datetime',
            'fiscal_year' => 'integer',
        ];
    }

    /** Timestamps reach the screens as "Y-m-d H:i", never as ISO strings with a timezone suffix. */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function boardMeeting(): BelongsTo
    {
        return $this->belongsTo(BoardMeeting::class);
    }

    public function financeCategory(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class, 'finance_category_id');
    }

    public function financeAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'finance_account_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    /** Who cancelled it (null when unknown, or for a live transaction). */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * A payment taken on the player page: its correction must go through
     * PlayerPaymentRecorder (subscription split, «دفع دين»), so debts stay right.
     */
    protected function isPlayerPayment(): Attribute
    {
        return Attribute::make(get: fn ($value, array $attributes) => ($attributes['transaction_type'] ?? 'income') === 'income'
            && ($attributes['related_entity_type'] ?? null) === 'Player'
            && ! empty($attributes['related_entity_id'])
            && (! empty($attributes['player_subscription_id'])
                || in_array($attributes['category'] ?? null, self::PLAYER_PAYMENT_CATEGORIES, true)));
    }

    /**
     * Leave out change owed to players: income and expense figures count what
     * the club earned and spent, not money it holds for a player. Works on an
     * Eloquent or a plain query on the transactions table. A null slug stays in.
     */
    public static function excludingChange(EloquentBuilder|QueryBuilder $query, string $column = 'transactions.category'): EloquentBuilder|QueryBuilder
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, self::CHANGE_CATEGORIES));
    }

    /** Only rows that count in income / expense figures (see excludingChange). */
    public function scopeCountsInResults(EloquentBuilder $query): void
    {
        self::excludingChange($query);
    }

    /**
     * A line of the change ledger: the change itself, its give-back or use
     * expense, or a payment made with change. The ledger pairs them, so such a
     * line is only cancelled, never edited in its money or copied.
     */
    public function isChangeLocked(): bool
    {
        return in_array($this->category, self::CHANGE_CATEGORIES, true)
            || $this->payment_method === self::CHANGE_METHOD;
    }

    /**
     * Which of these transactions another module points at by id (a coach
     * payment, a payment order, an equipment lot)? Such a row can only be
     * cancelled, never copied: the controller's linkRefusal() says the same per
     * row. Three queries for any number of rows, so lists carry it without N+1.
     *
     * @param  iterable<int>  $ids
     * @return array<int, true> the locked ids as keys
     */
    public static function copyLockedIds(iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return collect()
            ->merge(CoachPayment::whereIn('transaction_id', $ids)->pluck('transaction_id'))
            // A service payment's direct expense (spec 2026-12-25, P3): only cancelled, never copied.
            ->merge(ServicePayment::whereIn('transaction_id', $ids)->pluck('transaction_id'))
            ->merge(PaymentOrder::whereIn('transaction_id', $ids)->pluck('transaction_id'))
            ->merge(EquipmentItem::whereIn('purchase_transaction_id', $ids)->pluck('purchase_transaction_id'))
            // Change ledger lines (spec 2026-12-18, P5): the ledger pairs them.
            ->merge(static::whereIn('id', $ids)
                ->where(fn ($q) => $q->whereIn('category', self::CHANGE_CATEGORIES)->orWhere('payment_method', self::CHANGE_METHOD))
                ->pluck('id'))
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /**
     * The player a transaction is about. Only meaningful when
     * related_entity_type is 'Player' — callers check the type first
     * (see TransactionTitle::player()).
     */
    public function relatedPlayer(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'related_entity_id');
    }

    public function playerSubscription(): BelongsTo
    {
        return $this->belongsTo(PlayerSubscription::class);
    }

    public function playerSubscriptions(): HasMany
    {
        return $this->hasMany(PlayerSubscription::class);
    }

    /** Every recorded edit of this transaction (TransactionController::update). */
    public function revisions(): HasMany
    {
        return $this->hasMany(TransactionRevision::class);
    }

    /** The archived payment this one corrects (PlayerTransactionController::update). */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_transaction_id');
    }

    /** The payment(s) recorded in place of this one when it was corrected. */
    public function replacements(): HasMany
    {
        return $this->hasMany(self::class, 'replaces_transaction_id');
    }

    /**
     * The payments one receipt prints: this one, or its whole payment group by id.
     * A cancelled payment prints with the group's cancelled lines, a live one with
     * the live lines, so an edited line (archived and recreated) is not listed twice.
     *
     * @param  list<string>  $with
     * @return EloquentCollection<int, Transaction>
     */
    public function receiptLines(array $with = []): EloquentCollection
    {
        if (! $this->payment_group) {
            return (new EloquentCollection([$this]))->loadMissing($with);
        }

        return static::query()
            ->with($with)
            ->where('payment_group', $this->payment_group)
            ->where('archived', (bool) $this->archived)
            // A payment made with change shares its group with the change_applied expense: not printed.
            ->where('transaction_type', $this->transaction_type)
            ->orderBy('id')
            ->get();
    }
}
