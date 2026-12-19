<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change owed to players (spec 2026-12-18, P5): what a player paid beyond
 * what was due, kept as change the club owes them, and how each part was
 * settled (given back in cash, or used for a payment). players.change_owed
 * caches the open total next to outstanding_debt. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('player_change_owed')) {
            Schema::create('player_change_owed', function (Blueprint $table) {
                $table->id();
                $table->foreignId('player_id')->constrained('players')->cascadeOnDelete();
                $table->decimal('amount', 12, 2);
                $table->decimal('settled_amount', 12, 2)->default(0);
                $table->foreignId('source_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->uuid('payment_group')->nullable();
                $table->string('status', 16)->default('open');
                $table->timestamps();
                $table->index(['player_id', 'status']);
            });
        }

        if (! Schema::hasTable('player_change_settlements')) {
            Schema::create('player_change_settlements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('player_change_owed_id')->constrained('player_change_owed')->cascadeOnDelete();
                $table->string('kind', 16);
                $table->decimal('amount', 12, 2);
                $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('applied_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('players', 'change_owed')) {
            Schema::table('players', function (Blueprint $table) {
                $table->decimal('change_owed', 12, 2)->default(0)->after('outstanding_debt');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('players', 'change_owed')) {
            Schema::table('players', fn (Blueprint $table) => $table->dropColumn('change_owed'));
        }
        Schema::dropIfExists('player_change_settlements');
        Schema::dropIfExists('player_change_owed');
    }
};
