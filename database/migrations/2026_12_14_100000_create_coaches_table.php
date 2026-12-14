<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coach fees P1: the coaches list. A coach is an outside person, a player, a
 * board member or an app user; `name` is typed for an outside person and a
 * copy of the linked person's name otherwise (kept in step by the models).
 * `user_id` is also the optional login link of any kind (team access).
 * Money columns are read and written only with Finance rights.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('coaches')) {
            return;
        }

        Schema::create('coaches', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->foreignId('player_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('board_member_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('name', 200);
            $table->string('phone', 50)->nullable();
            $table->boolean('is_paid')->default(false);
            $table->decimal('default_rate', 12, 2)->nullable();
            $table->decimal('withholding_rate', 5, 2)->default(0);
            $table->string('bank_name', 150)->nullable();
            $table->string('rib', 30)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coaches');
    }
};
