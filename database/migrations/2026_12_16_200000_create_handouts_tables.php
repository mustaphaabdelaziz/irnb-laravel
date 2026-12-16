<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Handouts: free items given to players (a uniform, a gift). No money:
     * nothing here is read by debt, finance or subscription code.
     * See docs/superpowers/specs/2026-12-16-handouts-design.md.
     */
    public function up(): void
    {
        Schema::create('handouts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('details')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('handout_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('handout_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Targeting, same meaning as the subscription pivots: empty = all.
        Schema::create('category_handout', function (Blueprint $table) {
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('handout_id')->constrained()->cascadeOnDelete();
            $table->primary(['category_id', 'handout_id']);
        });

        Schema::create('branch_handout', function (Blueprint $table) {
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('handout_id')->constrained()->cascadeOnDelete();
            $table->primary(['branch_id', 'handout_id']);
        });

        Schema::create('handout_player_status', function (Blueprint $table) {
            $table->foreignId('handout_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_status_id')->constrained('player_statuses')->cascadeOnDelete();
            $table->primary(['handout_id', 'player_status_id']);
        });

        Schema::create('player_handouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->foreignId('handout_id')->constrained()->cascadeOnDelete();
            $table->date('taken_at')->nullable();
            $table->string('size', 30)->nullable();
            // Text, so "10A" works.
            $table->string('shirt_number', 10)->nullable();
            $table->foreignId('handed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['player_id', 'handout_id']);
            $table->index('handout_id');
        });

        // A row = that piece was taken. "No removing a ticked piece" is enforced
        // by the app, so a handout delete cascades cleanly.
        Schema::create('player_handout_pieces', function (Blueprint $table) {
            $table->foreignId('player_handout_id')->constrained()->cascadeOnDelete();
            $table->foreignId('handout_piece_id')->constrained()->cascadeOnDelete();
            $table->primary(['player_handout_id', 'handout_piece_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_handout_pieces');
        Schema::dropIfExists('player_handouts');
        Schema::dropIfExists('handout_player_status');
        Schema::dropIfExists('branch_handout');
        Schema::dropIfExists('category_handout');
        Schema::dropIfExists('handout_pieces');
        Schema::dropIfExists('handouts');
    }
};
