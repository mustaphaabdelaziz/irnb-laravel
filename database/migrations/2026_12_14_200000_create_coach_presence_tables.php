<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coach presence (coach fees P2): the coaches of each weekly slot, a coach
 * line per session (answered present / absent, price frozen when present),
 * and the old typed coach names already handled by the linking tool.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_coaches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_schedule_id')->constrained('training_schedules')->cascadeOnDelete();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('role', 20)->default('head');
            // Blank = the coach's default_rate.
            $table->decimal('rate', 12, 2)->nullable();
            $table->timestamps();
            $table->unique(['training_schedule_id', 'coach_id'], 'schedule_coaches_slot_coach_unique');
        });

        Schema::create('session_coaches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_session_id')->constrained('training_sessions')->cascadeOnDelete();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('role', 20)->default('head');
            // null = not answered; present | absent.
            $table->string('presence', 10)->nullable();
            // This line stands in for the (absent) line it points to.
            $table->foreignId('replaces_id')->nullable()->constrained('session_coaches')->nullOnDelete();
            // Frozen when the line becomes present; 0 for a volunteer.
            $table->decimal('rate', 12, 2)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
            $table->unique(['training_session_id', 'coach_id'], 'session_coaches_session_coach_unique');
            $table->index(['coach_id', 'presence'], 'session_coaches_coach_presence_index');
        });

        Schema::create('coach_name_links', function (Blueprint $table) {
            $table->id();
            // A coach name as typed on old sessions (trimmed). Matched exactly, like the
            // tool groups names in PHP: a binary collation on MySQL keeps "Walid"/"walid"
            // and «أحمد»/«احمد» apart (the default _ci collation folds them).
            $name = $table->string('name', 100)->unique();
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $name->collation('utf8mb4_bin');
            }
            // null = skipped.
            $table->foreignId('coach_id')->nullable()->constrained('coaches')->nullOnDelete();
            $table->decimal('rate', 12, 2)->nullable();
            $table->unsignedInteger('sessions_linked')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_name_links');
        Schema::dropIfExists('session_coaches');
        Schema::dropIfExists('schedule_coaches');
    }
};
