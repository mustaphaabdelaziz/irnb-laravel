<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment to a service's supplier (spec 2026-12-25, P3): straight as an
 * expense, or through a payment order. No withholding. It counts toward the
 * balance only while its expense is live; an order counts once it is paid.
 */
class ServicePayment extends Model
{
    use SerializesClubDates;

    public const EXPENSE = 'expense';

    public const PAYMENT_ORDER = 'payment_order';

    public const METHODS = [self::EXPENSE, self::PAYMENT_ORDER];

    public const COUNTED = 'counted';

    public const PENDING = 'pending';

    public const VOID = 'void';

    protected $fillable = [
        'service_id', 'payment_date', 'amount', 'period_from', 'period_to',
        'method', 'transaction_id', 'payment_order_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'service_id' => 'integer',
            'amount' => 'decimal:2',
            'transaction_id' => 'integer',
            'payment_order_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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

    /** Does a service payment go through this order? Then its amount and supplier are frozen. */
    public static function locksOrder(PaymentOrder $order): bool
    {
        return self::query()->where('payment_order_id', $order->id)->exists();
    }

    private static function live(?Transaction $transaction): bool
    {
        return $transaction !== null && ! $transaction->archived;
    }
}
