<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment to a paid coach: gross, withholding and the net cash paid. Paid
 * straight as an expense, or through a payment order. It counts toward the
 * balance only while its expense is live; an order counts once it is paid.
 */
class CoachPayment extends Model
{
    use SerializesClubDates;

    public const EXPENSE = 'expense';

    public const PAYMENT_ORDER = 'payment_order';

    public const METHODS = [self::EXPENSE, self::PAYMENT_ORDER];

    public const COUNTED = 'counted';

    public const PENDING = 'pending';

    public const VOID = 'void';

    protected $fillable = [
        'coach_id', 'payment_date', 'gross', 'withholding_rate', 'withheld', 'net', 'period_from', 'period_to',
        'method', 'transaction_id', 'payment_order_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'coach_id' => 'integer',
            'gross' => 'decimal:2',
            'withholding_rate' => 'decimal:2',
            'withheld' => 'decimal:2',
            'net' => 'decimal:2',
            'transaction_id' => 'integer',
            'payment_order_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    /** counted | pending | void (see the class comment). */
    public function state(): string
    {
        if ($this->method === self::EXPENSE) {
            return self::live($this->transaction) ? self::COUNTED : self::VOID;
        }
        $order = $this->paymentOrder;
        if ($order === null || $order->status === PaymentOrder::CANCELLED) {
            return self::VOID;
        }
        if ($order->status !== PaymentOrder::PAID) {
            return self::PENDING;
        }

        return self::live($order->transaction) ? self::COUNTED : self::VOID;
    }

    /** The day it counts on: a paid order's payment date, else the payment's own date. */
    public function countedOn(): string
    {
        $paidOn = $this->method === self::PAYMENT_ORDER && $this->paymentOrder?->status === PaymentOrder::PAID
            ? $this->paymentOrder->payment_date?->format('Y-m-d')
            : null;

        return $paidOn ?? $this->payment_date;
    }

    private static function live(?Transaction $transaction): bool
    {
        return $transaction !== null && ! $transaction->archived;
    }
}
