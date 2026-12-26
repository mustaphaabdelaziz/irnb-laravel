<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring services P3 (spec 2026-12-25): payments to a service's supplier,
 * as coach_payments without withholding. A payment counts while its expense
 * is live, or once its payment order is paid and that expense is live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id');
            $table->string('payment_date', 10);
            $table->decimal('amount', 12, 2);
            $table->string('period_from', 10)->nullable();
            $table->string('period_to', 10)->nullable();
            $table->string('method', 16); // expense | payment_order
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->unsignedBigInteger('payment_order_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique('transaction_id', 'service_payments_transaction_unique');
            $table->unique('payment_order_id', 'service_payments_order_unique');
            $table->index(['service_id', 'payment_date'], 'service_payments_service_date_index');
            $table->foreign('service_id', 'service_payments_service_fk')->references('id')->on('services')->restrictOnDelete();
            $table->foreign('transaction_id', 'service_payments_transaction_fk')->references('id')->on('transactions')->nullOnDelete();
            $table->foreign('payment_order_id', 'service_payments_order_fk')->references('id')->on('payment_orders')->nullOnDelete();
            $table->foreign('created_by', 'service_payments_created_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_payments');
    }
};
