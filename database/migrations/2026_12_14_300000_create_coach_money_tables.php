<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Coach fees P3: bonuses / deductions and payments of paid coaches. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coach_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('date', 10);
            $table->decimal('amount', 12, 2); // + bonus, − deduction
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['coach_id', 'date']);
        });

        Schema::create('coach_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('payment_date', 10);
            $table->decimal('gross', 12, 2);
            $table->decimal('withholding_rate', 5, 2)->default(0);
            $table->decimal('withheld', 12, 2)->default(0);
            $table->decimal('net', 12, 2);
            $table->string('period_from', 10)->nullable();
            $table->string('period_to', 10)->nullable();
            $table->string('method', 16); // expense | payment_order
            $table->foreignId('transaction_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            $table->foreignId('payment_order_id')->nullable()->unique()->constrained('payment_orders')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['coach_id', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_payments');
        Schema::dropIfExists('coach_adjustments');
    }
};
